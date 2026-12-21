<?php

namespace App\NotaFiscal\Support;

use App\Models\Nfe;
use DOMXPath;
use Illuminate\Validation\ValidationException;

final class TributacaoEncargos
{
    public const COMPONENTES = ['ibs_uf' => 'IBSUF', 'ibs_mun' => 'IBSMun', 'cbs' => 'CBS'];

    public function __construct(private readonly ComposicaoNfe $composicao) {}

    /**
     * @param  list<array<string, mixed>>  $rateio
     * @param  list<array<string, mixed>>  $declarados
     * @return list<array<string, mixed>>
     */
    public function calcular(Nfe $origem, array $rateio, array $declarados, string $data): array
    {
        $xml = $this->composicao->xml($origem);
        $declarados = array_column($declarados, null, 'item');
        if ($xml) {
            abort_unless($xml->evaluate('string(//n:infNFe/n:emit/n:CNPJ)') === $origem->cedente->cnpj
                && $xml->evaluate('string(//n:infNFe/n:dest/n:CPF | //n:infNFe/n:dest/n:CNPJ)') === $origem->cliente->documentoNumerico(),
                409, 'As partes da venda divergem do XML autorizado.');
            $emissao = $xml->evaluate('string(//n:infNFe/n:ide/n:dhEmi)');
            abort_if($emissao !== '' && substr($emissao, 0, 10) > $data, 422, 'O recebimento é anterior à emissão da venda.');
            abort_if($xml->query('//n:gCompraGov')->length > 0, 422, 'Compra governamental exige análise fiscal própria.');
        }
        $catalogo = json_decode(file_get_contents(resource_path('classificacoes-encargos-nfe.json')), true, 16, JSON_THROW_ON_ERROR);
        $itens = [];
        foreach ($rateio as $parte) {
            $ordem = $parte['item'];
            $original = $xml ? $this->lerItem($xml, $ordem) : null;
            if ($original && isset($declarados[$ordem])) {
                $this->invalido($ordem, 'A tributação já consta no XML. Omita este item da declaração.');
            }
            $dados = $original ?? $declarados[$ordem] ?? null;
            unset($declarados[$ordem]);
            $classe = $catalogo[$dados['c_class_trib'] ?? ''] ?? null;
            if (! $classe || $classe['cst'] !== $dados['cst']) {
                $this->invalido($ordem, 'Classificação ausente, incompatível ou não suportada para NF-e de débito.');
            }

            $item = $parte + [
                'cst' => $dados['cst'], 'c_class_trib' => $dados['c_class_trib'],
                'fonte' => $original ? 'xml' : 'declarada',
            ];
            if (in_array($dados['cst'], ['400', '410'], true)) {
                if (isset($dados['ibs_uf']) || isset($dados['ibs_mun']) || isset($dados['cbs']) || isset($dados['diferimento'])) {
                    $this->invalido($ordem, 'O CST não admite grupo de tributação.');
                }
                $itens[] = $item + ['base' => $parte['total'], 'ibs_uf' => '0.00', 'ibs_mun' => '0.00', 'cbs' => '0.00'];

                continue;
            }

            $taxas = $this->taxas($ordem, $dados, $classe, $original !== null);
            $itens[] = $item + $taxas + $this->impostos($parte['total'], $taxas, $data, $ordem);
        }
        if ($declarados) {
            throw ValidationException::withMessages(['tributacao_itens' => 'Há itens fora do rateio.']);
        }

        return $itens;
    }

    /** @return array<string, mixed>|null */
    private function lerItem(DOMXPath $xml, int $ordem): ?array
    {
        $det = "//n:infNFe/n:det[@nItem='{$ordem}']";
        if ($xml->query($det)->length !== 1) {
            $this->invalido($ordem, 'Item não encontrado no XML da venda.');
        }
        $grupo = $det.'/n:imposto/n:IBSCBS';
        if ($xml->query($grupo)->length === 0) {
            return null;
        }
        if ($xml->query($grupo.'//*[self::n:gDevTrib or self::n:gTribRegular or self::n:gTribCompraGov or self::n:gIBSCBSMono or self::n:gEstornoCred]')->length) {
            $this->invalido($ordem, 'O XML contém um regime específico que exige conferência.');
        }

        $ler = fn (string $campo): string => $xml->evaluate("string({$grupo}/{$campo})");
        $dados = ['cst' => $ler('n:CST'), 'c_class_trib' => $ler('n:cClassTrib')];
        if ($xml->query($grupo.'/n:gIBSCBS')->length > 0) {
            foreach (self::COMPONENTES as $campo => $tag) {
                $no = "n:gIBSCBS/n:g{$tag}";
                $dados[$campo] = $ler("{$no}/n:p{$tag}");
                if ($xml->query("{$grupo}/{$no}/n:gRed")->length) {
                    $dados['reducao'][$campo] = $ler("{$no}/n:gRed/n:pRedAliq");
                    $dados['efetiva'][$campo] = $ler("{$no}/n:gRed/n:pAliqEfet");
                }
                if ($xml->query("{$grupo}/{$no}/n:gDif")->length) {
                    $dados['diferimento'][$campo] = $ler("{$no}/n:gDif/n:pDif");
                }
            }
        }

        return $dados;
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  array{cst:string, reducao_ibs:int, reducao_cbs:int}  $classe
     * @return array<string, array<string, string>>
     */
    private function taxas(int $ordem, array $dados, array $classe, bool $original): array
    {
        $reduzido = in_array($dados['cst'], ['200', '515'], true);
        $diferido = in_array($dados['cst'], ['510', '515'], true);
        if ($diferido !== isset($dados['diferimento']) || ($original && $reduzido !== isset($dados['reducao']))) {
            $this->invalido($ordem, 'Redução ou diferimento incompatível com o CST.');
        }
        $taxas = [];
        foreach (self::COMPONENTES as $campo => $tag) {
            $aliquota = $this->percentual($dados[$campo] ?? null, $ordem);
            $taxas['aliquotas'][$campo] = $aliquota;
            $efetiva = $aliquota;
            if ($reduzido) {
                $reducao = $this->percentual($classe[$campo === 'cbs' ? 'reducao_cbs' : 'reducao_ibs'], $ordem);
                $efetiva = bcadd(bcdiv(bcmul($aliquota, bcsub('100', $reducao, 4), 8), '100', 10), '0.00005', 4);
                if ($original && ($this->percentual($dados['reducao'][$campo] ?? null, $ordem) !== $reducao
                    || $this->percentual($dados['efetiva'][$campo] ?? null, $ordem) !== $efetiva)) {
                    $this->invalido($ordem, 'Redução ou alíquota efetiva divergente do XML. Confira a vigência da tabela.');
                }
                $taxas['reducao'][$campo] = $reducao;
            }
            $taxas['efetivas'][$campo] = $efetiva;
            if ($diferido) {
                $taxas['diferimento'][$campo] = $this->percentual($dados['diferimento'][$campo] ?? null, $ordem);
            }
        }
        if (! $reduzido && ! array_diff($taxas['aliquotas'], ['0.0000'])) {
            $this->invalido($ordem, 'Confira as alíquotas nominais da operação.');
        }

        return $taxas;
    }

    private function percentual(mixed $valor, int $ordem): string
    {
        if (! is_scalar($valor) || ! preg_match('/^\d{1,3}(?:\.\d{1,4})?$/D', (string) $valor) || bccomp((string) $valor, '100', 4) > 0) {
            $this->invalido($ordem, 'Percentual inválido ou ausente.');
        }

        return bcadd((string) $valor, '0', 4);
    }

    private function invalido(int $ordem, string $motivo): never
    {
        throw ValidationException::withMessages(['tributacao_itens' => "Item {$ordem}. {$motivo}"]);
    }

    /**
     * @param  array<string, array<string, string>>  $taxas
     * @return array<string, mixed>
     */
    private function impostos(string $total, array $taxas, string $data, int $ordem): array
    {
        $taxa = '0';
        foreach ($taxas['efetivas'] as $nome => $percentual) {
            $exigivel = bcsub('100', $taxas['diferimento'][$nome] ?? '0', 4);
            $taxa = bcadd($taxa, bcdiv(bcmul($percentual, $exigivel, 8), '100', 10), 10);
        }
        $inclui = $data >= '2027-01-01';
        $estimativa = $inclui
            ? bcadd(bcdiv(bcmul($total, '100', 2), bcadd('100', $taxa, 10), 12), '0.005', 2)
            : $total;

        /** Cada componente pode arredondar tributo e diferimento em sentidos opostos. */
        foreach (['0', '-0.01', '0.01', '-0.02', '0.02', '-0.03', '0.03'] as $ajuste) {
            $base = bcadd($estimativa, $ajuste, 2);
            if (bccomp($base, '0', 2) <= 0) {
                continue;
            }
            $soma = $base;
            $valores = ['base' => $base];
            foreach ($taxas['efetivas'] as $nome => $aliquota) {
                $bruto = bcdiv(bcmul($base, $aliquota, 6), '100', 8);
                $valor = bcadd($bruto, '0.005', 2);
                if (isset($taxas['diferimento'][$nome])) {
                    $diferido = bcadd(bcdiv(bcmul($bruto, $taxas['diferimento'][$nome], 12), '100', 14), '0.005', 2);
                    $valores['diferidos'][$nome] = $diferido;
                    $valor = bcsub($valor, $diferido, 2);
                }
                $valores[$nome] = $valor;
                $soma = bcadd($soma, $valor, 2);
            }
            if (! $inclui || bccomp($soma, $total, 2) === 0) {
                return $valores;
            }
        }
        $this->invalido($ordem, 'A base e os tributos arredondados não fecham o valor recebido.');
    }
}
