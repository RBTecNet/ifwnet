<?php

namespace App\NotaNacional\Actions;

use App\Jobs\GerarDanfsePdfJob;
use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\Exceptions\NfseHttpException;
use App\NotaNacional\Exceptions\NfseRejeitadaException;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\NfseXmlMetadataExtractor;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use RuntimeException;

class EnviarDpsAction
{
    public function __construct(
        private readonly Factory $http,
        private readonly NfseXmlMetadataExtractor $xmlMetadataExtractor,
        private readonly ObterPdfNfseAction $obterPdfNfse,
    ) {}

    public function execute(Nfse $nfse, Cedente $cedente): Nfse
    {
        if ($nfse->status !== Nfse::STATUS_PENDENTE) {
            throw new RuntimeException('Somente DPS preparada e pendente pode ser transmitida.');
        }
        $nfse->update(['status' => Nfse::STATUS_PROCESSANDO]);

        return $this->enviar($nfse, $cedente);
    }

    private function enviar(Nfse $nfse, Cedente $cedente): Nfse
    {
        $xmlAssinado = $nfse->xml_assinado;

        if (blank($xmlAssinado)) {
            throw new RuntimeException('xml_assinado ausente na NFS-e. Execute AssinarXmlDpsAction antes de enviar.');
        }

        $client = NotaNacionalApiClient::forCedente($cedente, $this->http, AmbienteNfse::paraNota($nfse, $cedente), $nfse->versao_schema ?? '1.01');

        $loteB64 = $this->compactarParaBase64($xmlAssinado);
        $payload = [
            'dpsXmlGZipB64' => $loteB64,
        ];

        try {
            $retorno = $client->postSefin('/nfse', $payload);
        } catch (NfseHttpException $e) {
            if (! in_array($e->statusHttp(), [400, 422])) {
                throw $e;
            }
            $retorno = json_decode($e->corpoResposta(), true) ?: [];
            $retorno['_http_status'] = $e->statusHttp();
            $retorno['_raw_response_body'] = $e->corpoResposta();
        }

        $nfseTransmitida = $this->persistirRetorno($nfse, $retorno, $xmlAssinado, $payload, $cedente);
        $nfseTransmitida->setAttribute('ultimo_status_http_transmissao', data_get($retorno, '_http_status'));

        return $nfseTransmitida;
    }

    private function compactarParaBase64(string $xml): string
    {
        $gzipped = gzencode($xml, 9);

        if ($gzipped === false) {
            throw new RuntimeException('Falha ao compactar o XML da DPS com GZip.');
        }

        return base64_encode($gzipped);
    }

    /**
     * @param  array<string, mixed>  $retorno
     */
    private function persistirRetorno(Nfse $nfse, array $retorno, string $xmlAssinado, array $payload, Cedente $cedente): Nfse
    {
        $rawBody = (string) data_get($retorno, '_raw_response_body', '');

        $lote = data_get($retorno, 'Lote', []);
        $documento = is_array($lote) && count($lote) > 0 ? $lote[0] : [];

        $statusProcessamento = strtoupper(trim((string) (
            data_get($documento, 'StatusProcessamento')
            ?? data_get($retorno, 'StatusProcessamento')
            ?? ''
        )));
        $alertas = data_get($documento, 'Alertas') ?? data_get($retorno, 'alertas');
        $chaveAcesso = data_get($documento, 'ChaveAcesso') ?? data_get($retorno, 'chaveAcesso');
        $nsuRecepcao = data_get($documento, 'NsuRecepcao') ?? data_get($retorno, 'nsuRecepcao');
        $nfseXmlGZipB64 = data_get($retorno, 'nfseXmlGZipB64');

        $erros = $this->parsearErros($documento, $retorno);

        $statusLocal = $this->resolverStatusLocal($statusProcessamento, $erros, $chaveAcesso, $nfseXmlGZipB64);
        $xmlNfse = $this->descompactarXmlBase64($nfseXmlGZipB64);
        $xmlMetadata = $this->xmlMetadataExtractor->extract($xmlNfse);
        $dataEmissaoRecebida = $this->resolverDataEmissaoRecebida($retorno, $xmlMetadata);

        \Log::info('NFS-e Nacional metadata extraction', [
            'context' => 'EnviarDpsAction',
            'nfse_id' => $nfse->id,
            'cobranca_id' => $nfse->cobranca_id,
            'status_local' => $statusLocal,
            'xml_nfse_present' => filled($xmlNfse),
            'numero_nfse' => $xmlMetadata['numero_nfse'],
            'numero_nfse_source' => $xmlMetadata['numero_nfse'] !== null ? 'xml_nfse' : null,
            'codigo_verificacao' => $xmlMetadata['codigo_verificacao'],
            'serie_nfse' => $xmlMetadata['serie_nfse'],
            'chave_acesso_xml' => $xmlMetadata['chave_acesso'],
            'data_emissao_recebida' => $dataEmissaoRecebida,
        ]);

        // Garante que NFS-e rejeitada sempre persiste pelo menos um erro com detalhes
        if ($statusLocal === Nfse::STATUS_REJEITADA && count($erros) === 0) {
            $erros = $this->errosFallback($documento, $rawBody);
        }

        $atualizacoes = [
            'status' => $statusLocal,
            'xml_assinado' => $xmlAssinado,
            // M6: não duplicar o payload base64+gzip inteiro na linha da nota (o xml_assinado já
            // está persistido). Guarda apenas um descritor compacto do envio.
            'xml_envio' => json_encode([
                'hash_sha256' => hash('sha256', (string) data_get($payload, 'dpsXmlGZipB64', '')),
                'tamanho_b64' => strlen((string) data_get($payload, 'dpsXmlGZipB64', '')),
                'enviado_em' => now()->toIso8601String(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'xml_nfse' => $xmlNfse,
            'numero_nfse' => $xmlMetadata['numero_nfse'] ?? $nfse->numero_nfse,
            'codigo_verificacao' => $xmlMetadata['codigo_verificacao'] ?? $nfse->codigo_verificacao,
            'serie_nfse' => $xmlMetadata['serie_nfse'] ?? $nfse->serie_nfse,
            'data_emissao' => $dataEmissaoRecebida ?? $nfse->data_emissao,
            'mensagens_alerta' => is_array($alertas) ? $alertas : null,
            'mensagens_erro' => $statusLocal === Nfse::STATUS_REJEITADA ? $erros : null,
            'processado_em' => now(),
        ];

        if (filled($chaveAcesso)) {
            $atualizacoes['chave_acesso'] = (string) $chaveAcesso;
        }

        if (filled($nsuRecepcao)) {
            $atualizacoes['nsu'] = (int) $nsuRecepcao;
        }

        $nfse->fill($atualizacoes)->save();

        $this->garantirPdfAutorizado($nfse, $cedente);

        \Log::info('NFS-e Nacional persistence result', [
            'context' => 'EnviarDpsAction',
            'nfse_id' => $nfse->id,
            'cobranca_id' => $nfse->cobranca_id,
            'status_final' => $nfse->status,
            'data_emissao_recebida' => $dataEmissaoRecebida,
            'data_emissao_persistida' => $nfse->data_emissao?->toIso8601String(),
            'chave_acesso' => $nfse->chave_acesso,
            'status' => $nfse->status,
            'numero_nfse_persistido' => $nfse->numero_nfse,
            'codigo_verificacao_persistido' => $nfse->codigo_verificacao,
            'serie_nfse_persistida' => $nfse->serie_nfse,
        ]);

        if ($statusLocal === Nfse::STATUS_REJEITADA) {
            $partes = array_map(
                fn ($e) => blank($e['codigo'])
                    ? $e['descricao']
                    : sprintf('[%s] %s', $e['codigo'], $e['descricao']),
                $erros,
            );
            throw new NfseRejeitadaException('NFS-e Rejeitada: '.implode(' | ', $partes));
        }

        return $nfse->fresh();
    }

    private function garantirPdfAutorizado(Nfse $nfse, Cedente $cedente): void
    {
        if ($nfse->status !== Nfse::STATUS_AUTORIZADA || blank($nfse->chave_acesso)) {
            return;
        }

        // A geração do DANFSe (chamada HTTP externa) é despachada para fora do caminho
        // crítico de transmissão. Assim, uma falha de PDF NÃO reabre a transmissão de uma
        // nota já autorizada (evita reenvio → E0014 → duplicidade). Ver GerarDanfsePdfJob.
        GerarDanfsePdfJob::dispatch($nfse->id)->afterCommit();
    }

    /**
     * Extrai e normaliza erros de múltiplas estruturas de resposta da API NFS-e Nacional.
     *
     * Ordem de tentativa:
     *  1. Lote[0].Erros / Lote[0].erros
     *  2. Lote[0].MensagemRetorno / Lote[0].ListaMensagemRetorno.MensagemRetorno
     *  3. Raiz: erros / mensagens
     *
     * @return array<int, array{codigo: string, descricao: string}>
     */
    private function parsearErros(array $documento, array $retorno): array
    {
        $candidatos = [
            data_get($documento, 'Erros'),
            data_get($documento, 'erros'),
            data_get($documento, 'MensagemRetorno'),
            data_get($documento, 'ListaMensagemRetorno.MensagemRetorno'),
            data_get($retorno, 'erros'),
            data_get($retorno, 'mensagens'),
        ];

        foreach ($candidatos as $candidato) {
            if (is_array($candidato) && count($candidato) > 0) {
                return array_values(array_map($this->normalizarItemErro(...), $candidato));
            }
        }

        return [];
    }

    /**
     * Fallback para quando a rejeição não contém erros estruturados.
     *
     * @return array<int, array{codigo: string, descricao: string}>
     */
    private function errosFallback(array $documento, string $rawBody): array
    {
        $codMsg = data_get($documento, 'CodMsg') ?? data_get($documento, 'codMsg') ?? '';
        $xMsg = data_get($documento, 'XMsg') ?? data_get($documento, 'xMsg') ?? '';

        if (filled($xMsg)) {
            return [['codigo' => (string) $codMsg, 'descricao' => (string) $xMsg]];
        }

        if (filled($rawBody)) {
            return [['codigo' => '', 'descricao' => 'Resposta da API: '.$rawBody]];
        }

        return [['codigo' => '', 'descricao' => 'NFS-e rejeitada sem detalhes disponíveis na resposta da API.']];
    }

    /**
     * Normaliza um item de erro para {codigo, descricao}.
     * Trata variações de chave (maiúsculas/minúsculas) e diferentes nomes de campo entre provedores.
     *
     * @return array{codigo: string, descricao: string}
     */
    private function normalizarItemErro(mixed $item): array
    {
        if (! is_array($item)) {
            return ['codigo' => '', 'descricao' => (string) $item];
        }

        $codigo = data_get($item, 'Codigo') ?? data_get($item, 'codigo') ?? data_get($item, 'campo') ?? '';
        $descricao = data_get($item, 'Descricao') ?? data_get($item, 'descricao')
            ?? data_get($item, 'Mensagem') ?? data_get($item, 'mensagem')
            ?? data_get($item, 'XMsg') ?? data_get($item, 'xMsg') ?? '';
        $complemento = trim((string) (data_get($item, 'Complemento') ?? data_get($item, 'complemento') ?? ''));

        return array_filter([
            'codigo' => (string) $codigo,
            'descricao' => trim((string) $descricao.($complemento === '' ? '' : ' '.$complemento)),
            'complemento' => $complemento,
        ], fn ($valor, $chave) => $chave !== 'complemento' || $valor !== '', ARRAY_FILTER_USE_BOTH);
    }

    private function resolverDataEmissaoRecebida(array $retorno, array $xmlMetadata): ?string
    {
        $candidatos = [
            data_get($retorno, 'data_emissao'),
            data_get($retorno, 'DataEmissao'),
            $xmlMetadata['data_emissao'],
            data_get($retorno, 'dataHoraProcessamento'),
            data_get($retorno, 'DataHoraProcessamento'),
        ];

        foreach ($candidatos as $valor) {
            if (! is_string($valor) || trim($valor) === '') {
                continue;
            }

            try {
                return Carbon::parse(trim($valor))->toDateTimeString();
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $erros
     */
    private function resolverStatusLocal(string $statusProcessamento, array $erros, mixed $chaveAcesso, mixed $nfseXmlGZipB64): string
    {
        if ($statusProcessamento === 'REJEITADO' || count($erros) > 0) {
            return Nfse::STATUS_REJEITADA;
        }

        if (filled($chaveAcesso) || filled($nfseXmlGZipB64)) {
            return Nfse::STATUS_AUTORIZADA;
        }

        return Nfse::STATUS_PROCESSANDO;
    }

    private function descompactarXmlBase64(mixed $xmlCompactado): ?string
    {
        if (! is_string($xmlCompactado) || trim($xmlCompactado) === '') {
            return null;
        }

        $decoded = base64_decode($xmlCompactado, true);

        if ($decoded === false) {
            throw new RuntimeException('Falha ao decodificar a NFS-e retornada pela API em base64.');
        }

        $xml = gzdecode($decoded);

        if ($xml === false) {
            throw new RuntimeException('Falha ao descompactar a NFS-e retornada pela API.');
        }

        return $xml;
    }
}
