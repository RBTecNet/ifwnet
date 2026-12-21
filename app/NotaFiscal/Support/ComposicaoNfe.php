<?php

namespace App\NotaFiscal\Support;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\Services\Fiscal\RateioFinanceiro;
use DOMDocument;
use DOMXPath;
use Illuminate\Validation\ValidationException;

final class ComposicaoNfe
{
    public const DESPESAS = ['valor_frete' => 'vFrete', 'valor_seguro' => 'vSeg', 'outras_despesas' => 'vOutro'];

    public function __construct(private readonly NfeXmlStorage $xmls) {}

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public static function distribuirDespesas(array $dados): array
    {
        $pesos = [];
        foreach ($dados['itens'] as $i => $item) {
            $bruto = round(round((float) $item['quantidade'], 4) * round((float) $item['valor_unitario'], 4), 2);
            $pesos[$i] = RateioFinanceiro::centavos($bruto) - RateioFinanceiro::centavos($item['desconto'] ?? 0);
            if ($pesos[$i] < 0) {
                throw ValidationException::withMessages(["itens.{$i}.desconto" => 'Desconto maior que o valor do item.']);
            }
        }
        foreach (self::DESPESAS as $campo => $tag) {
            $total = RateioFinanceiro::centavos($dados[$campo] ?? 0);
            if (array_column($dados['itens'], $campo) !== []) {
                $parcelas = array_map(fn (array $item): int => RateioFinanceiro::centavos($item[$campo] ?? 0), $dados['itens']);
                if (isset($dados[$campo]) && $total !== array_sum($parcelas)) {
                    throw ValidationException::withMessages([$campo => 'O total deve conferir com a soma dos itens.']);
                }
                $total = array_sum($parcelas);
            } else {
                $parcelas = RateioFinanceiro::distribuir($total, $pesos);
            }
            $dados[$campo] = RateioFinanceiro::reais($total);
            foreach ($parcelas as $i => $centavos) {
                $dados['itens'][$i][$campo] = RateioFinanceiro::reais($centavos);
            }
        }

        return $dados;
    }

    public function xml(Nfe $origem): ?DOMXPath
    {
        $conteudo = $this->xmls->ler($origem->xml_path);
        if ($conteudo === null) {
            abort_if(filled($origem->xml_path), 409, 'Recupere o XML da venda antes de ratear os encargos.');

            return null;
        }
        $doc = new DOMDocument;
        abort_unless(@$doc->loadXML($conteudo, LIBXML_NONET) && $doc->doctype === null, 422, 'XML de origem inválido.');
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        abort_unless($xpath->query('//n:infNFe')->length === 1
            && $xpath->evaluate('string(//n:infNFe/@Id)') === 'NFe'.$origem->chave_acesso,
            409, 'XML de origem divergente da chave autorizada.');

        return $xpath;
    }

    /** @return array<int, int> Valor financeiro de cada item em centavos, antes das baixas. */
    public function pesos(Nfe $nota): array
    {
        $xml = $this->xml($nota);
        $liquidos = $totais = $componentes = [];
        foreach ($nota->itens as $item) {
            $numero = (int) $item->ordem;
            $det = "//n:infNFe/n:det[@nItem='{$numero}']";
            $ler = fn (string $campo): string => (string) $xml?->evaluate("string({$det}/{$campo})");
            $produto = $ler('n:prod/n:vProd');
            $liquidos[$numero] = $produto === ''
                ? RateioFinanceiro::centavos($item->valor_total)
                : RateioFinanceiro::centavos($produto) - RateioFinanceiro::centavos($ler('n:prod/n:vDesc') ?: 0);
            $vItem = $ler('n:vItem');
            if ($vItem !== '') {
                $totais[$numero] = RateioFinanceiro::centavos($vItem);
            }
            foreach (self::DESPESAS as $campo => $tag) {
                $valor = $ler('n:prod/n:'.$tag);
                $componentes[$campo][$numero] = RateioFinanceiro::centavos($valor === '' ? ($item->$campo ?? 0) : $valor);
            }
        }
        if ($totais) {
            abort_unless(count($totais) === count($liquidos), 422, 'XML com vItem incompleto.');
        } else {
            $totais = $liquidos;
            foreach (self::DESPESAS as $campo => $tag) {
                $global = (string) $xml?->evaluate("string(//n:infNFe/n:total/n:ICMSTot/n:{$tag})");
                $parcelas = $componentes[$campo];
                $total = $global === '' ? RateioFinanceiro::centavos($nota->$campo ?? 0) : RateioFinanceiro::centavos($global);
                if (array_sum($parcelas) === 0 && $total > 0) {
                    $parcelas = RateioFinanceiro::distribuir($total, $liquidos);
                } elseif (($global !== '' || $total > 0) && array_sum($parcelas) !== $total) {
                    abort(422, "O total de {$tag} diverge do detalhamento da venda.");
                }
                foreach ($parcelas as $numero => $valor) {
                    $totais[$numero] += $valor;
                }
            }
        }
        abort_if(! $totais || min($totais) < 0 || array_sum($totais) !== RateioFinanceiro::centavos($nota->valor_total),
            422, 'O total financeiro dos itens não confere com a venda. Confira o XML e os componentes.');

        return $totais;
    }

    /**
     * @param  array<int, int>  $pesos
     * @return array<int, int>
     */
    public function descontarDevolucoes(Nfe $nota, array $pesos, bool $informados): array
    {
        $devolucoes = Nfe::query()->where('project_id', $nota->project_id)
            ->where('cedente_id', $nota->cedente_id)->where('ambiente', $nota->ambiente->value)
            ->where('chave_referenciada', $nota->chave_acesso)->where('status', NfeStatus::Autorizada->value)
            ->with('itens')->get();
        if ($devolucoes->isEmpty()) {
            return $pesos;
        }
        $porProduto = $nota->itens->groupBy('produto_id');
        $quantidades = [];
        foreach ($devolucoes as $devolucao) {
            abort_if($devolucao->itens->isEmpty(), 422, 'Devolução sem itens para conciliação.');
            foreach ($devolucao->itens as $item) {
                $candidatos = $porProduto->get($item->produto_id);
                if (! $item->produto_id || $candidatos?->count() !== 1) {
                    abort_unless($informados, 422, 'Devolução ambígua. Informe saldos_itens já líquidos das devoluções.');

                    continue;
                }
                $numero = $candidatos->first()->ordem;
                $quantidades[$numero] = bcadd($quantidades[$numero] ?? '0', $item->quantidade, 4);
            }
        }
        foreach ($nota->itens as $item) {
            $numero = $item->ordem;
            if (! isset($quantidades[$numero])) {
                continue;
            }
            $restante = bcsub($item->quantidade, $quantidades[$numero], 4);
            abort_if(bccomp($item->quantidade, '0', 4) <= 0 || bccomp($restante, '0', 4) < 0,
                422, 'Confira as quantidades faturadas e devolvidas.');
            $proporcao = bcdiv(bcmul((string) $pesos[$numero], $restante, 4), $item->quantidade, 6);
            $pesos[$numero] = (int) bcadd($proporcao, '0.5', 0);
        }

        return $pesos;
    }
}
