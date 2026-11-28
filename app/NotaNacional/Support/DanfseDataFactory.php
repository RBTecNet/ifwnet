<?php

namespace App\NotaNacional\Support;

use App\Models\Nfse;
use App\Models\NfseRecebida;
use App\NotaNacional\DTO\DanfseData;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMXPath;

/**
 * Monta o {@see DanfseData} consumido pelo layout do DANFSe, tanto para NFS-e emitidas
 * (model Nfse + cobrança) quanto para NFS-e recebidas via NSU (somente o XML).
 */
class DanfseDataFactory
{
    private const NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    public function __construct(
        private readonly NfseRecebidaXmlParser $parser,
    ) {}

    /**
     * Preserva exatamente a lógica do antigo DanfsePdfGenerator::dados() (D8 — sem mudança
     * de comportamento na emissão).
     */
    public function fromNfse(Nfse $nfse): DanfseData
    {
        $nfse->loadMissing(['cedente']);

        $cobranca = null;
        $cliente = $cobranca?->cliente;
        $cedente = $nfse->cedente;

        $prestadorNome = trim((string) ($nfse->prestador_razao_social ?: $cedente?->razao_social ?: ''));
        $prestadorDocumento = trim((string) ($nfse->prestador_cnpj ?: $cedente?->cnpj ?: ''));
        $prestadorEndereco = $this->enderecoCedente($cedente);
        $tomadorNome = trim((string) ($nfse->tomador_nome ?: $cliente?->razao_social ?: $cliente?->nome_fantasia ?: ''));
        $tomadorDocumento = trim((string) ($nfse->tomador_documento ?: $cliente?->cnpj ?: $cliente?->cpf ?: ''));
        $tomadorEndereco = trim((string) ($nfse->tomador_endereco ?: $this->enderecoCliente($cliente)));
        $chaveAcesso = trim((string) $nfse->chave_acesso);
        [$temTarja, $textoTarja, $situacaoLabel] = $this->tarjaNfse($nfse->status);

        $campos = [
            'ambiente' => $this->ambiente((string) ($nfse->ambiente ?: config('nfse_nacional.ambiente', ''))),
            'numero_nfse' => trim((string) ($nfse->numero_nfse ?: '-')),
            'serie_nfse' => trim((string) ($nfse->serie_nfse ?: '-')),
            'codigo_verificacao' => trim((string) ($nfse->codigo_verificacao ?: '-')),
            'status' => $situacaoLabel,
            'finalidade' => 'Normal',
            'data_emissao' => $this->formatarDataHora($nfse->data_emissao ?? $nfse->processado_em ?? $nfse->updated_at),
            'data_dps' => $this->formatarDataHora($nfse->data_emissao ?? $nfse->created_at),
            'competencia' => $this->formatarCompetencia($nfse->competencia ?? $nfse->data_emissao ?? $nfse->created_at),
            'numero_dps' => trim((string) ($nfse->numero_dps ?: '-')),
            'serie_dps' => trim((string) ($nfse->serie_dps ?: '-')),
            'chave_acesso' => $chaveAcesso,
            'url_consulta' => 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave='.$chaveAcesso,
            'prestador_nome' => $prestadorNome,
            'prestador_documento' => $prestadorDocumento,
            'prestador_im' => trim((string) ($nfse->prestador_inscricao_municipal ?: $cedente?->im ?: '-')),
            'prestador_endereco' => $prestadorEndereco,
            'prestador_municipio_uf' => $this->municipioUf($cedente?->cidade ?? null, $cedente?->uf ?? null),
            'prestador_codigo_cep' => $this->codigoCep($cedente?->codigo_municipio ?? $cedente?->cod_municipio ?? null, $cedente?->cep ?? null),
            'prestador_telefone' => trim((string) ($cedente?->telefone ?? $cedente?->celular ?? '-')),
            'prestador_email' => trim((string) ($cedente?->email ?? '-')),
            'tomador_nome' => $tomadorNome,
            'tomador_documento' => $tomadorDocumento,
            'tomador_im' => trim((string) ($cliente?->im ?? '-')),
            'tomador_telefone' => trim((string) ($nfse->tomador_telefone ?: $cliente?->celular ?: $cliente?->telefone ?: '-')),
            'tomador_email' => trim((string) ($nfse->tomador_email ?: $cliente?->email ?: '-')),
            'tomador_endereco' => $tomadorEndereco,
            'tomador_municipio_uf' => $this->municipioUf($cliente?->cidade ?? null, $cliente?->uf ?? null),
            'tomador_codigo_cep' => $this->codigoCep($cliente?->codigo_municipio ?? $cliente?->cod_municipio ?? null, $cliente?->cep ?? null),
            'descricao_servico' => trim((string) $nfse->descricao_servico),
            'codigo_tributacao_nacional' => trim((string) $nfse->codigo_tributacao_nacional),
            'codigo_tributacao_municipal' => trim((string) $nfse->codigo_tributacao_municipal),
            'codigo_nbs' => trim((string) $nfse->codigo_nbs),
            'codigo_municipio_prestacao' => trim((string) $nfse->codigo_municipio_prestacao),
            'local_prestacao' => $this->localPrestacaoNfse($nfse, $cedente),
            'valor_servico' => $this->dinheiro((float) $nfse->valor_servico),
            'valor_iss' => $this->dinheiro((float) $nfse->valor_iss),
            'valor_pis' => $this->dinheiro((float) $nfse->valor_pis),
            'valor_cofins' => $this->dinheiro((float) $nfse->valor_cofins),
            'valor_csll' => $this->dinheiro((float) $nfse->valor_csll),
            'valor_liquido' => $this->dinheiro((float) ($nfse->valor_liquido ?: $nfse->valor_servico)),
            'iss_retido' => $nfse->iss_retido ? 'Sim' : 'Não',
            // O XML da NFS-e é o que traz os valores de IBS/CBS já apurados; na falta dele,
            // o XML da própria DPS ao menos devolve os códigos que declaramos.
            ...$this->grupoIbsCbs((string) ($nfse->xml_nfse ?: $nfse->xml_dps)),
        ];

        return new DanfseData($campos, $temTarja, $textoTarja);
    }

    /**
     * Constrói os dados do DANFSe de uma NFS-e recebida via NSU a partir do XML persistido.
     * A situação corrente (D5) define a tarja — nota cancelada gera um único PDF, com tarja.
     */
    public function fromNfseRecebida(NfseRecebida $nota): DanfseData
    {
        $xml = (string) $nota->xml;
        $base = $this->parser->parseNfse($xml);
        $extras = $this->extrairCamposLayout($xml);

        $cedente = $nota->cedente;
        $ambiente = $this->ambiente((string) ($cedente?->fiscal?->ambiente_nfse ?? config('nfse_nacional.ambiente', '')));
        $chaveAcesso = (string) $nota->chave_acesso;

        [$cancelada, $textoTarja, $situacaoLabel] = $this->tarja($nota->situacao);

        $campos = [
            'ambiente' => $ambiente,
            'numero_nfse' => trim((string) ($nota->numero_nfse ?: '-')),
            'serie_nfse' => trim((string) ($nota->serie_nfse ?: '-')),
            'codigo_verificacao' => trim((string) ($nota->codigo_verificacao ?: '-')),
            'status' => $situacaoLabel,
            'finalidade' => 'Normal',
            'data_emissao' => $this->formatarDataHora($nota->data_emissao),
            'data_dps' => $this->formatarDataHora($nota->data_emissao),
            'competencia' => $extras['competencia'] !== '' ? $extras['competencia'] : $this->formatarCompetencia($nota->data_emissao),
            'numero_dps' => $extras['numero_dps'] !== '' ? $extras['numero_dps'] : '-',
            'serie_dps' => $extras['serie_dps'] !== '' ? $extras['serie_dps'] : trim((string) ($nota->serie_nfse ?: '-')),
            'chave_acesso' => $chaveAcesso,
            'url_consulta' => 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave='.$chaveAcesso,
            'prestador_nome' => trim((string) ($nota->prestador_nome ?: '-')),
            'prestador_documento' => trim((string) ($nota->prestador_documento ?: '-')),
            'prestador_im' => $extras['prestador_im'] !== '' ? $extras['prestador_im'] : '-',
            'prestador_endereco' => $extras['prestador_endereco'],
            'prestador_municipio_uf' => $extras['prestador_municipio_uf'],
            'prestador_codigo_cep' => $extras['prestador_codigo_cep'],
            'prestador_telefone' => '-',
            'prestador_email' => '-',
            'tomador_nome' => trim((string) ($nota->tomador_nome ?: '-')),
            'tomador_documento' => trim((string) ($nota->tomador_documento ?: '-')),
            'tomador_im' => '-',
            'tomador_telefone' => '-',
            'tomador_email' => '-',
            'tomador_endereco' => $extras['tomador_endereco'],
            'tomador_municipio_uf' => $extras['tomador_municipio_uf'],
            'tomador_codigo_cep' => $extras['tomador_codigo_cep'],
            'descricao_servico' => $extras['descricao_servico'],
            'codigo_tributacao_nacional' => $extras['codigo_tributacao_nacional'],
            'codigo_tributacao_municipal' => $extras['codigo_tributacao_municipal'],
            'codigo_nbs' => $extras['codigo_nbs'],
            'codigo_municipio_prestacao' => $extras['codigo_municipio_prestacao'],
            'local_prestacao' => $extras['local_prestacao'],
            'valor_servico' => $this->dinheiro((float) $base['valor_servico']),
            'valor_iss' => $this->dinheiro((float) $base['valor_iss']),
            'valor_pis' => $this->dinheiro(0.0),
            'valor_cofins' => $this->dinheiro(0.0),
            'valor_csll' => $this->dinheiro(0.0),
            'valor_liquido' => $this->dinheiro((float) ($base['valor_liquido'] ?: $base['valor_servico'])),
            'iss_retido' => 'Não',
            ...$this->grupoIbsCbs($xml),
        ];

        return new DanfseData($campos, $cancelada, $textoTarja);
    }

    /**
     * Grupo IBS/CBS para o quadro do DANFSe.
     *
     * Os CÓDIGOS são declarados por nós na DPS; os VALORES são apurados pela Calculadora de
     * Tributos do sistema nacional e só existem no XML da NFS-e gerada. Quando a nota ainda
     * não tem esse XML — ou saiu sem o grupo, o que vale até 31/12/2026 — os campos ficam
     * com traço. Traço é honesto; "R$ 0,00" afirmaria que o imposto é zero.
     *
     * @return array<string, string>
     */
    private function grupoIbsCbs(string $xml): array
    {
        $vazio = [
            'ibscbs_cst_classtrib' => '-',
            'ibscbs_indicador_operacao' => '-',
            'ibscbs_valor_ibs' => '-',
            'ibscbs_valor_cbs' => '-',
        ];

        if (trim($xml) === '') {
            return $vazio;
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml)) {
            return $vazio;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('nfse', self::NAMESPACE);

        $cst = $this->no($xpath, ['//nfse:IBSCBS/nfse:valores/nfse:trib/nfse:CST', '//nfse:IBSCBS/nfse:valores/nfse:trib/nfse:gIBSCBS/nfse:CST', '//nfse:gIBSCBS/nfse:CST']);
        $classTrib = $this->no($xpath, ['//nfse:IBSCBS/nfse:valores/nfse:trib/nfse:cClassTrib', '//nfse:IBSCBS/nfse:valores/nfse:trib/nfse:gIBSCBS/nfse:cClassTrib', '//nfse:gIBSCBS/nfse:cClassTrib']);
        $indOp = $this->no($xpath, ['//nfse:IBSCBS/nfse:cIndOp', '//nfse:cIndOp']);

        // Totais apurados: só existem na NFS-e devolvida pelo sistema nacional.
        $valorIbs = $this->no($xpath, ['//nfse:IBSCBS/nfse:totCIBS/nfse:gIBS/nfse:vIBSTot']);
        $valorCbs = $this->no($xpath, ['//nfse:IBSCBS/nfse:totCIBS/nfse:gCBS/nfse:vCBS']);

        $localidade = $this->no($xpath, ['//nfse:IBSCBS/nfse:cLocalidadeIncid']);

        return [
            'ibscbs_cst_classtrib' => $cst !== '' || $classTrib !== ''
                ? trim("{$cst} / {$classTrib}", ' /')
                : '-',
            'ibscbs_indicador_operacao' => $indOp !== ''
                ? ($localidade !== '' ? "{$indOp} / {$localidade}" : $indOp)
                : '-',
            'ibscbs_valor_ibs' => $valorIbs !== '' ? $this->dinheiro((float) $valorIbs) : '-',
            'ibscbs_valor_cbs' => $valorCbs !== '' ? $this->dinheiro((float) $valorCbs) : '-',
        ];
    }

    /**
     * @return array{0: bool, 1: ?string, 2: string}
     */
    private function tarja(string $situacao): array
    {
        return match ($situacao) {
            NfseRecebida::SITUACAO_CANCELADA => [true, 'CANCELADA', 'CANCELADA'],
            NfseRecebida::SITUACAO_SUBSTITUIDA => [true, 'SUBSTITUÍDA', 'SUBSTITUÍDA'],
            NfseRecebida::SITUACAO_BLOQUEADA => [true, 'BLOQUEADA', 'BLOQUEADA'],
            default => [false, null, 'NORMAL'],
        };
    }

    /**
     * @return array{0: bool, 1: ?string, 2: string}
     */
    private function tarjaNfse(?string $situacao): array
    {
        return match ($situacao) {
            Nfse::STATUS_CANCELADA => [true, 'CANCELADA', 'CANCELADA'],
            Nfse::STATUS_SUBSTITUIDA => [true, 'SUBSTITUÍDA', 'SUBSTITUÍDA'],
            default => [false, null, mb_strtoupper((string) ($situacao ?: '-'))],
        };
    }

    /**
     * Extrai do XML os campos que o layout usa e o parser de ingestão não persiste.
     *
     * @return array<string, string>
     */
    private function extrairCamposLayout(string $xml): array
    {
        $vazio = [
            'descricao_servico' => '', 'codigo_tributacao_nacional' => '', 'codigo_tributacao_municipal' => '',
            'codigo_nbs' => '', 'codigo_municipio_prestacao' => '', 'competencia' => '', 'numero_dps' => '',
            'serie_dps' => '', 'prestador_im' => '', 'prestador_endereco' => '', 'prestador_municipio_uf' => '',
            'prestador_codigo_cep' => '', 'tomador_endereco' => '', 'tomador_municipio_uf' => '',
            'tomador_codigo_cep' => '', 'local_prestacao' => '',
        ];

        if (trim($xml) === '') {
            return $vazio;
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml)) {
            return $vazio;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('nfse', self::NAMESPACE);

        $dCompet = $this->no($xpath, ['//nfse:infDPS/nfse:dCompet']);
        $competencia = '';

        if ($dCompet !== '') {
            try {
                $competencia = Carbon::parse($dCompet)->format('m/Y');
            } catch (\Throwable) {
                $competencia = '';
            }
        }

        return [
            'descricao_servico' => $this->no($xpath, ['//nfse:serv/nfse:cServ/nfse:xDescServ', '//nfse:xDescServ']),
            'codigo_tributacao_nacional' => $this->no($xpath, ['//nfse:cServ/nfse:cTribNac', '//nfse:cTribNac']),
            'codigo_tributacao_municipal' => $this->no($xpath, ['//nfse:cServ/nfse:cTribMun', '//nfse:cTribMun']),
            'codigo_nbs' => $this->no($xpath, ['//nfse:cServ/nfse:cNBS', '//nfse:cNBS']),
            'codigo_municipio_prestacao' => $this->no($xpath, ['//nfse:serv/nfse:locPrest/nfse:cLocPrestacao', '//nfse:cLocPrestacao']),
            'competencia' => $competencia,
            'numero_dps' => $this->no($xpath, ['//nfse:infDPS/nfse:nDPS', '//nfse:nDPS']),
            'serie_dps' => $this->no($xpath, ['//nfse:infDPS/nfse:serie']),
            'prestador_im' => $this->no($xpath, ['//nfse:emit/nfse:IM', '//nfse:prest/nfse:IM']),
            'prestador_endereco' => $this->endereco($xpath, ['//nfse:infNFSe/nfse:emit/nfse:enderNac', '//nfse:infDPS/nfse:prest/nfse:end/nfse:endNac', '//nfse:infDPS/nfse:prest/nfse:end']),
            'prestador_municipio_uf' => $this->no($xpath, ['//nfse:infNFSe/nfse:emit/nfse:enderNac/nfse:cMun', '//nfse:infNFSe/nfse:xLocEmi']),
            'prestador_codigo_cep' => $this->no($xpath, ['//nfse:infNFSe/nfse:emit/nfse:enderNac/nfse:CEP']),
            'tomador_endereco' => $this->endereco($xpath, ['//nfse:infDPS/nfse:toma/nfse:end/nfse:endNac', '//nfse:infDPS/nfse:toma/nfse:end']),
            'tomador_municipio_uf' => $this->no($xpath, ['//nfse:infDPS/nfse:toma/nfse:end/nfse:endNac/nfse:cMun']),
            'tomador_codigo_cep' => $this->no($xpath, ['//nfse:infDPS/nfse:toma/nfse:end/nfse:endNac/nfse:CEP']),
            'local_prestacao' => $this->no($xpath, ['//nfse:serv/nfse:locPrest/nfse:cLocPrestacao']) ?: 'Brasil',
        ];
    }

    /**
     * @param  array<int, string>  $expressoes
     */
    private function no(DOMXPath $xpath, array $expressoes): string
    {
        foreach ($expressoes as $expressao) {
            $nodes = $xpath->evaluate($expressao);

            if ($nodes instanceof \DOMNodeList && $nodes->length > 0) {
                $valor = trim((string) $nodes->item(0)?->nodeValue);

                if ($valor !== '') {
                    return $valor;
                }
            }
        }

        return '';
    }

    /**
     * @param  array<int, string>  $bases
     */
    private function endereco(DOMXPath $xpath, array $bases): string
    {
        foreach ($bases as $base) {
            $partes = [
                $this->no($xpath, [$base.'/nfse:xLgr']),
                $this->no($xpath, [$base.'/nfse:nro']),
                $this->no($xpath, [$base.'/nfse:xBairro']),
                $this->no($xpath, [$base.'/nfse:CEP']) ? 'CEP: '.$this->no($xpath, [$base.'/nfse:CEP']) : '',
            ];

            $endereco = implode(' | ', array_filter($partes, fn (string $p): bool => $p !== ''));

            if ($endereco !== '') {
                return $endereco;
            }
        }

        return '';
    }

    private function enderecoCedente(mixed $cedente): string
    {
        if (! $cedente) {
            return '';
        }

        $cidadeUf = collect([$cedente->cidade ?? null, $cedente->uf ?? null])
            ->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')
            ->implode(' - ');

        return collect([
            $cedente->endereco ?? null,
            $cedente->bairro ?? null,
            $cidadeUf,
            $cedente->cep ? 'CEP: '.$cedente->cep : null,
        ])->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')->implode(' | ');
    }

    private function enderecoCliente(mixed $cliente): string
    {
        if (! $cliente) {
            return '';
        }

        $cidadeUf = collect([$cliente->cidade ?? null, $cliente->uf ?? null])
            ->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')
            ->implode(' - ');

        return collect([
            $cliente->logradouro ?? $cliente->endereco ?? null,
            $cliente->numero ?? null,
            $cliente->bairro ?? null,
            $cidadeUf,
            $cliente->cep ? 'CEP: '.$cliente->cep : null,
        ])->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')->implode(' | ');
    }

    private function formatarDataHora(mixed $data): string
    {
        if ($data instanceof CarbonInterface) {
            return $data->format('d/m/Y H:i');
        }

        if (blank($data)) {
            return '-';
        }

        return Carbon::parse($data)->format('d/m/Y H:i');
    }

    private function formatarCompetencia(mixed $data): string
    {
        if ($data instanceof CarbonInterface) {
            return $data->format('m/Y');
        }

        if (blank($data)) {
            return '-';
        }

        return Carbon::parse($data)->format('m/Y');
    }

    private function dinheiro(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }

    private function ambiente(string $ambiente): string
    {
        $normalizado = str($ambiente)->ascii()->lower()->value();

        return match (true) {
            str_contains($normalizado, 'homolog'),
            str_contains($normalizado, 'restrita'),
            $normalizado === '2' => 'Produção Restrita',
            str_contains($normalizado, 'producao'),
            str_contains($normalizado, 'produção'),
            $normalizado === '1' => 'Produção',
            default => filled($ambiente) ? mb_strtoupper($ambiente) : '-',
        };
    }

    private function municipioUf(mixed $cidade, mixed $uf): string
    {
        return collect([$cidade, $uf])
            ->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')
            ->implode(' / ');
    }

    private function codigoCep(mixed $codigoMunicipio, mixed $cep): string
    {
        return collect([$codigoMunicipio, $cep ? 'CEP '.$cep : null])
            ->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')
            ->implode(' / ');
    }

    private function localPrestacaoNfse(Nfse $nfse, mixed $cedente): string
    {
        $cidadeUf = $this->municipioUf($cedente?->cidade ?? null, $cedente?->uf ?? null);

        return collect([
            $nfse->codigo_municipio_prestacao ?: null,
            $cidadeUf !== '' ? $cidadeUf : null,
            'Brasil',
        ])->filter()->implode(' / ');
    }
}
