<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\NfseXmlMetadataExtractor;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;

class ConsultarNotaAction
{
    public function __construct(
        private readonly Factory $http,
        private readonly NfseXmlMetadataExtractor $xmlMetadataExtractor,
        private readonly ObterPdfNfseAction $obterPdfNfse,
    ) {}

    public function execute(string $chaveAcesso): Nfse
    {
        $nfse = Nfse::query()
            ->with('cedente.fiscal')
            ->where('chave_acesso', $chaveAcesso)
            ->firstOrFail();
        $cedente = $this->resolverCedente($nfse);
        $retorno = NotaNacionalApiClient::forCedente($cedente, $this->http, AmbienteNfse::paraNota($nfse, $cedente), $nfse->versao_schema ?? '1.01')
            ->getSefin('/nfse/'.$chaveAcesso);
        $xmlNfse = $this->resolverXmlNfse($retorno, $nfse->xml_nfse);
        $xmlMetadata = $this->xmlMetadataExtractor->extract($xmlNfse);
        $dataEmissaoRecebida = $this->resolverDataEmissaoRecebida($retorno, $xmlMetadata);

        \Log::info('NFS-e Nacional metadata extraction', [
            'context' => 'ConsultarNotaAction',
            'nfse_id' => $nfse->id,
            'cobranca_id' => $nfse->cobranca_id,
            'chave_acesso_consulta' => $chaveAcesso,
            'numero_nfse' => data_get($retorno, 'numero_nfse') ?? $xmlMetadata['numero_nfse'],
            'numero_nfse_source' => data_get($retorno, 'numero_nfse') !== null ? 'payload' : ($xmlMetadata['numero_nfse'] !== null ? 'xml_nfse' : null),
            'codigo_verificacao' => data_get($retorno, 'codigo_verificacao') ?? $xmlMetadata['codigo_verificacao'],
            'serie_nfse' => $xmlMetadata['serie_nfse'],
            'data_emissao_recebida' => $dataEmissaoRecebida,
        ]);

        $nfse->fill([
            'status' => $this->normalizarStatus(data_get($retorno, 'status'), $xmlMetadata['chave_acesso'] === $nfse->chave_acesso && in_array($nfse->status, ['pendente', 'processando', 'rejeitada']) ? Nfse::STATUS_AUTORIZADA : $nfse->status),
            'xml_nfse' => $xmlNfse,
            'mensagens_erro' => data_get($retorno, 'mensagens_erro'),
            'mensagens_alerta' => data_get($retorno, 'mensagens_alerta'),
            'numero_nfse' => data_get($retorno, 'numero_nfse') ?? $xmlMetadata['numero_nfse'] ?? $nfse->numero_nfse,
            'codigo_verificacao' => data_get($retorno, 'codigo_verificacao') ?? $xmlMetadata['codigo_verificacao'] ?? $nfse->codigo_verificacao,
            'serie_nfse' => $xmlMetadata['serie_nfse'] ?? $nfse->serie_nfse,
            'data_emissao' => $dataEmissaoRecebida ?? $nfse->data_emissao,
            'processado_em' => now(),
            'tentativas_consulta' => $nfse->tentativas_consulta + 1,
        ]);
        $nfse->save();

        $this->garantirPdfAutorizado($nfse);

        \Log::info('NFS-e Nacional persistence result', [
            'context' => 'ConsultarNotaAction',
            'nfse_id' => $nfse->id,
            'cobranca_id' => $nfse->cobranca_id,
            'numero_nfse_persistido' => $nfse->numero_nfse,
            'codigo_verificacao_persistido' => $nfse->codigo_verificacao,
            'serie_nfse_persistida' => $nfse->serie_nfse,
            'data_emissao_recebida' => $dataEmissaoRecebida,
            'data_emissao_persistida' => $nfse->data_emissao?->toIso8601String(),
        ]);

        return $nfse->fresh();
    }

    private function resolverCedente(Nfse $nfse): Cedente
    {
        return $nfse->cedente;
    }

    private function garantirPdfAutorizado(Nfse $nfse): void
    {
        if ($nfse->status !== Nfse::STATUS_AUTORIZADA || blank($nfse->chave_acesso)) {
            return;
        }

        $caminhoPdf = $this->obterPdfNfse->execute($nfse->chave_acesso, $this->resolverCedente($nfse));

        \Log::info('NFS-e Nacional PDF ensured', [
            'context' => 'ConsultarNotaAction',
            'nfse_id' => $nfse->id,
            'cobranca_id' => $nfse->cobranca_id,
            'chave_acesso' => $nfse->chave_acesso,
            'pdf_path' => $caminhoPdf,
        ]);
    }

    private function resolverXmlNfse(array $retorno, ?string $xmlAtual): ?string
    {
        $xmlNfse = data_get($retorno, 'xml_nfse');

        if (is_string($xmlNfse) && trim($xmlNfse) !== '') {
            return $xmlNfse;
        }

        $xmlCompactado = data_get($retorno, 'nfseXmlGZipB64');

        if (! is_string($xmlCompactado) || trim($xmlCompactado) === '') {
            return $xmlAtual;
        }

        $decoded = base64_decode($xmlCompactado, true);

        if ($decoded === false) {
            return $xmlAtual;
        }

        $xml = gzdecode($decoded);

        return $xml === false ? $xmlAtual : $xml;
    }

    private function normalizarStatus(mixed $status, string $statusAtual): string
    {
        $statusNormalizado = strtolower(trim((string) $status));

        return in_array($statusNormalizado, [
            Nfse::STATUS_PENDENTE,
            Nfse::STATUS_PROCESSANDO,
            Nfse::STATUS_AUTORIZADA,
            Nfse::STATUS_REJEITADA,
            Nfse::STATUS_CANCELADA,
        ], true) ? $statusNormalizado : $statusAtual;
    }

    private function resolverDataEmissaoRecebida(array $retorno, array $xmlMetadata): ?string
    {
        $candidatos = [
            data_get($retorno, 'data_emissao'),
            data_get($retorno, 'DataEmissao'),
            $xmlMetadata['data_emissao'],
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
}
