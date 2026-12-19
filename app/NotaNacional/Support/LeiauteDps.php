<?php

namespace App\NotaNacional\Support;

use DOMDocument;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SimpleXMLElement;

/** Esquemas nacionais de produção de 09/02/2026 e 08/12/2026. */
final class LeiauteDps
{
    /** @var array<string, array<string, array{tipo: string, limite: int}>> */
    private array $tipos = [];

    public function __construct(private readonly string $versao)
    {
        if (! in_array($versao, ['1.01', '1.02'], true)) {
            throw new RuntimeException('Versão da DPS inválida.');
        }
    }

    public static function especial(string $codigo): bool
    {
        return in_array(substr($codigo, 0, 4), ['9902', '9903', '9904', '9905'], true);
    }

    /**
     * Os grupos opcionais seguem os nomes do XSD. Só as tags do tipo permitido
     * são serializadas, sempre na ordem do esquema, independente da ordem do JSON.
     *
     * @param  array<string, mixed>|null  $dados
     * @return array<string, mixed>|null
     */
    public function grupo(string $tipo, ?array $dados, string $campo): ?array
    {
        if ($dados === null) {
            return null;
        }

        if ($this->tipos === []) {
            $this->carregarTipos();
        }
        $campos = $this->tipos[$tipo] ?? throw new RuntimeException("Tipo da DPS desconhecido: {$tipo}.");
        if ($dados === [] || array_diff_key($dados, $campos)) {
            throw ValidationException::withMessages([$campo => 'Grupo vazio ou com campos desconhecidos no leiaute da DPS.']);
        }

        $grupo = [];
        foreach ($campos as $nome => ['tipo' => $subtipo, 'limite' => $limite]) {
            if (! isset($dados[$nome])) {
                continue;
            }
            $valor = $dados[$nome];
            $caminho = $campo.'.'.$nome;
            if ($limite > 1) {
                if (! is_array($valor) || ! array_is_list($valor) || ! $valor || count($valor) > $limite) {
                    throw ValidationException::withMessages([$caminho => "Informe uma lista de 1 a {$limite} itens."]);
                }
                foreach ($valor as $indice => $item) {
                    $grupo[$nome][] = $this->valor($subtipo, $item, $caminho.'.'.$indice);
                }
            } else {
                $grupo[$nome] = $this->valor($subtipo, $valor, $caminho);
            }
        }

        if (! $grupo) {
            throw ValidationException::withMessages([$campo => 'Informe ao menos um valor para este grupo.']);
        }

        return $grupo;
    }

    private function valor(string $tipo, mixed $valor, string $campo): mixed
    {
        if (isset($this->tipos[$tipo]) && is_array($valor)) {
            return $this->grupo($tipo, $valor, $campo);
        }
        if (isset($this->tipos[$tipo]) || ! is_scalar($valor) || is_bool($valor)) {
            throw ValidationException::withMessages([$campo => 'Formato incompatível com o leiaute da DPS.']);
        }
        if (str_starts_with($tipo, 'TSDec') && preg_match('/^-?\d+\.\d$/D', (string) $valor)) {
            return $valor.'0';
        }

        return $valor;
    }

    private function carregarTipos(): void
    {
        $schema = new DOMDocument;
        $schema->load(resource_path("nfse/{$this->versao}/tiposComplexos_v{$this->versao}.xsd"), LIBXML_NONET);
        foreach ($schema->getElementsByTagName('complexType') as $tipo) {
            foreach ($tipo->getElementsByTagName('element') as $elemento) {
                $this->tipos[$tipo->getAttribute('name')][$elemento->getAttribute('name')] = [
                    'tipo' => $elemento->getAttribute('type'),
                    'limite' => (int) ($elemento->getAttribute('maxOccurs') ?: 1),
                ];
            }
        }
    }

    public function validar(DOMDocument $documento): void
    {
        $arquivo = match ($documento->documentElement->localName) {
            'DPS' => "DPS_v{$this->versao}.xsd",
            'pedRegEvento' => "pedRegEvento_v{$this->versao}.xsd",
        };

        $anterior = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            if (! $documento->schemaValidate(resource_path("nfse/{$this->versao}/{$arquivo}"))) {
                $erro = libxml_get_errors()[0] ?? null;
                preg_match('/\}([a-zA-Z0-9]+)/', $erro?->message ?? '', $tag);
                $campo = $tag[1] ?? $documento->documentElement->localName;
                throw ValidationException::withMessages(['xml' => "Campo {$campo} inválido ou incompleto no leiaute nacional {$this->versao}."]);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }

        if ($this->versao === '1.02' && $documento->documentElement->localName === 'DPS') {
            $this->validarValores(simplexml_import_dom($documento)->infDPS);
        }
    }

    private function validarValores(SimpleXMLElement $dps): void
    {
        $locacao = $dps->IBSCBS->imovel->gLocacao ?? null;
        $condominio = $dps->IBSCBS->condominios ?? null;
        $valorServico = (string) $dps->valores->vServPrest->vServ;
        $ajusteExterior = (string) ($dps->valores->vAjusteBC->vAjusteBCIBSCBSComExt ?? '0');
        if (bccomp($ajusteExterior, '-'.$valorServico, 2) < 0) {
            throw ValidationException::withMessages(['ajuste_base_calculo' => 'O ajuste negativo excede o valor da operação.']);
        }

        if ($locacao !== null) {
            $percentual = (string) $locacao->pCopropriedade;
            if (bccomp($percentual, '100', 2) > 0) {
                throw ValidationException::withMessages(['ibs_cbs.imovel' => 'A copropriedade não pode exceder 100%.']);
            }
            $quota = static fn (string $total): string => bcdiv(bcadd(bcmul($total, $percentual, 4), '0.5', 4), '100', 2);
            $servico = $quota((string) $locacao->vTotOper);
            $incondicionado = $quota((string) ($locacao->vDescIncondTot ?? '0'));
            $condicionado = $quota((string) ($locacao->vDescCondTot ?? '0'));
        } elseif ($condominio !== null) {
            $servico = '0';
            $incondicionado = '0';
            $condicionado = '0';
            $tipos = [];
            foreach ($condominio->gCobranca as $cobranca) {
                $tipo = (string) $cobranca->tpCobranca;
                if ($tipo !== '99' && isset($tipos[$tipo])) {
                    throw ValidationException::withMessages(['ibs_cbs.condominios' => 'Tipo de cobrança duplicado.']);
                }
                $tipos[$tipo] = true;
                $valor = (string) $cobranca->vCobranca;
                if (isset($cobranca->gDetCobranca)) {
                    $soma = '0';
                    foreach ($cobranca->gDetCobranca as $item) {
                        $soma = bcadd($soma, (string) $item->vDetCobranca, 2);
                    }
                    if (bccomp($soma, $valor, 2) !== 0) {
                        throw ValidationException::withMessages(['ibs_cbs.condominios' => 'O detalhamento deve somar o valor da cobrança.']);
                    }
                }
                $servico = bcadd($servico, $valor, 2);
            }
            foreach ($condominio->gDesconto as $desconto) {
                if ((string) $desconto->tpDesconto === '1') {
                    $incondicionado = bcadd($incondicionado, (string) $desconto->vDesconto, 2);
                } else {
                    $condicionado = bcadd($condicionado, (string) $desconto->vDesconto, 2);
                }
            }
        } else {
            return;
        }

        if (bccomp($servico, $valorServico, 2) !== 0) {
            throw ValidationException::withMessages(['valor_servico' => 'O valor diverge da participação na locação ou da soma das cobranças.']);
        }
        $descontos = $dps->valores->vDescCondIncond;
        if (bccomp($incondicionado, (string) ($descontos->vDescIncond ?? '0'), 2) !== 0
            || bccomp($condicionado, (string) ($descontos->vDescCond ?? '0'), 2) !== 0) {
            throw ValidationException::withMessages(['descontos' => 'Os descontos divergem dos valores da operação.']);
        }
    }
}
