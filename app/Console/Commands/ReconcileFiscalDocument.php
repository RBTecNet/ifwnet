<?php

namespace App\Console\Commands;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\Nfse;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaNacional\Actions\ConsultarNotaAction;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\NfseXmlMetadataExtractor;
use App\Services\Fiscal\FiscalGuard;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NFePHP\NFe\Complements;

class ReconcileFiscalDocument extends Command
{
    protected $signature = 'fiscal:reconciliar-documento
        {tipo : Tipo do documento (nfe ou nfse)}
        {id : ID do documento no banco}
        {--hash= : Hash de conferência da trava cedente:{id} (obrigatório quando --liberar-trava)}
        {--operador= : Nome do operador responsável}
        {--motivo= : Motivo da reconciliação (15 a 500 caracteres)}
        {--referencia= : Protocolo ou ticket de referência}
        {--executor-parado : Confirma que não há worker/requisição em andamento}
        {--fisco-conferido : Confirma que o estado no Fisco foi verificado}
        {--liberar-trava : Libera a trava cedente:{id} se o documento for resolvido e não restarem pendências}';

    protected $description = 'Reconcilia NF-e/NFS-e em estado pendente mesmo com trava durável retida, com auditoria';

    public function handle(): int
    {
        $tipo = strtolower((string) $this->argument('tipo'));
        $id = (int) $this->argument('id');
        $operator = trim((string) $this->option('operador'));
        $reason = trim((string) $this->option('motivo'));
        $reference = trim((string) $this->option('referencia'));
        $hash = (string) ($this->option('hash') ?? '');
        $shouldRelease = (bool) $this->option('liberar-trava');

        if (! in_array($tipo, ['nfe', 'nfse'], true) || $id <= 0
            || ! $this->option('executor-parado') || ! $this->option('fisco-conferido')
            || mb_strlen($operator) < 3 || mb_strlen($operator) > 100
            || mb_strlen($reason) < 15 || mb_strlen($reason) > 500
            || mb_strlen($reference) < 3 || mb_strlen($reference) > 255
            || ($shouldRelease && ! preg_match('/\A[a-f0-9]{64}\z/', $hash))) {
            $this->error('Informe tipo (nfe|nfse), ID válido, operador, motivo, referência e confirme as conferências.');

            return self::FAILURE;
        }

        $doc = $tipo === 'nfe' ? Nfe::find($id) : Nfse::find($id);
        if (! $doc) {
            $this->error('Documento não encontrado.');

            return self::FAILURE;
        }

        $resource = FiscalGuard::forCedente((int) $doc->cedente_id);
        $lock = Cache::lock('fiscal-guard-'.$resource, config('fiscal.lock_seconds'));
        if (! $lock->get()) {
            $this->error('Outra operação está em andamento para '.$resource.'.');

            return self::FAILURE;
        }

        try {
            $resolved = $tipo === 'nfe'
                ? $this->reconcileNfe($doc)
                : $this->reconcileNfse($doc);

            if (! $resolved) {
                $this->error('Não foi possível resolver o documento de forma conclusiva.');

                return self::FAILURE;
            }

            if ($shouldRelease) {
                $exitCode = $this->call('fiscal:liberar-trava', [
                    'hash' => $hash,
                    '--resource' => $resource,
                    '--operador' => $operator,
                    '--motivo' => $reason,
                    '--referencia' => $reference,
                    '--executor-parado' => true,
                    '--fisco-conferido' => true,
                ]);
                if ($exitCode !== self::SUCCESS) {
                    return self::FAILURE;
                }
            }

            $this->info("Documento {$tipo}:{$id} reconciliado com sucesso ({$resource}).");

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function reconcileNfe(Nfe $nfe): bool
    {
        if (! in_array($nfe->status, [NfeStatus::Transmitindo, NfeStatus::AguardandoRetorno], true)) {
            $this->warn('NF-e não está em estado pendente (status atual: '.$nfe->status->value.').');

            return true;
        }
        if (blank($nfe->chave_acesso)) {
            $this->error('NF-e sem chave de acesso para consulta na SEFAZ.');

            return false;
        }

        $res = app(NfeGatewayContract::class)->consultarChave($nfe->emitenteFiscal(), $nfe->chave_acesso);
        if ($res->autorizada()) {
            $store = app(NfeXmlStorage::class);
            $signed = $store->ler($nfe->xml_path);
            if (! $signed || ! $res->xmlBruto) {
                $this->error('XML assinado e protocolo são necessários para autorizar a NF-e.');

                return false;
            }
            $xml = Complements::toAuthorize($signed, $res->xmlBruto);
            $nfe->update([
                'status' => NfeStatus::Autorizada,
                'protocolo' => $res->protocolo,
                'codigo_retorno' => $res->codigo,
                'motivo_retorno' => $res->motivo,
                'xml_path' => $store->guardarNota($nfe, $xml),
                'autorizada_em' => $nfe->autorizada_em ?? now(),
            ]);

            return true;
        }

        if ($res->denegada()) {
            $nfe->update([
                'status' => NfeStatus::Denegada,
                'codigo_retorno' => $res->codigo,
                'motivo_retorno' => $res->motivo,
            ]);

            return true;
        }

        // Somente 217 confirma explicitamente ausência da NF-e na base da SEFAZ.
        // Qualquer outro código (vazio, desconhecido, 103, 105, 108, 109...) é inconclusivo: mantém pendente e retém a trava.
        if (trim($res->codigo) === '217') {
            $nfe->update([
                'status' => NfeStatus::Rejeitada,
                'codigo_retorno' => $res->codigo,
                'motivo_retorno' => $res->motivo,
            ]);

            return true;
        }

        $this->warn('SEFAZ retornou estado ainda não conclusivo ('.$res->codigo.'): '.$res->motivo);

        return false;
    }

    private function reconcileNfse(Nfse $nfse): bool
    {
        if ($nfse->status !== 'processando') {
            $this->warn('NFS-e não está em estado processando (status atual: '.$nfse->status.').');

            return true;
        }

        if (blank($nfse->chave_acesso)) {
            $dpsId = app(NfseXmlMetadataExtractor::class)->extractDpsId($nfse->xml_assinado);
            if (! $dpsId) {
                $this->error('DPS assinada indisponível para consulta na SEFIN.');

                return false;
            }
            $result = NotaNacionalApiClient::forCedente(
                $nfse->cedente,
                app(Factory::class),
                AmbienteNfse::paraNota($nfse, $nfse->cedente),
                $nfse->versao_schema ?? '1.01'
            )->getSefin('/dps/'.rawurlencode($dpsId));
            $key = $result['chaveAcesso'] ?? $result['ChaveAcesso'] ?? data_get($result, 'Lote.0.ChaveAcesso');
            if (! is_string($key) || ! NfseXmlMetadataExtractor::chaveValida($key)) {
                $this->warn('A SEFIN não retornou chave para esta DPS.');

                return false;
            }
            $nfse->update(['chave_acesso' => $key]);
        }

        $updated = app(ConsultarNotaAction::class)->execute($nfse->chave_acesso);
        if ($updated->status === 'processando') {
            return false;
        }

        if ($updated->isAutorizada() && $updated->substitui_nfse_id) {
            $updated->nfseSubstituida()->update(['status' => Nfse::STATUS_SUBSTITUIDA]);
        }

        return DB::table('nfses')->where('id', $updated->id)->where('status', '!=', 'processando')->exists();
    }
}
