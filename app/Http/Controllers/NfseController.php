<?php

namespace App\Http\Controllers;

use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\Actions\AssinarXmlDpsAction;
use App\NotaNacional\Actions\CancelarNfseAction;
use App\NotaNacional\Actions\ConsultarNotaAction;
use App\NotaNacional\Actions\EnviarDpsAction;
use App\NotaNacional\Actions\GerarXmlDpsAction;
use App\NotaNacional\Actions\PrepararDpsAction;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\DTO\DpsData;
use App\NotaNacional\DTO\IbsCbsData;
use App\NotaNacional\DTO\ServicoData;
use App\NotaNacional\DTO\TomadorData;
use App\NotaNacional\DTO\ValoresData;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\DanfsePdfGenerator;
use App\NotaNacional\Support\NfseXmlMetadataExtractor;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NfseController
{
    public function index(Request $r)
    {
        $query = app(ProjectAccess::class)->scopeFiscalRecords(Nfse::query(), $r);
        if ($r->filled('empresa_id')) {
            app(ProjectAccess::class)->authorizeCedente($r, $r->integer('empresa_id'));
            $query->where('cedente_id', $r->integer('empresa_id'));
        }

        return $query->orderByDesc('id')->paginate(20);
    }

    public function show(Nfse $nfse)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfse->project_id, (int) $nfse->cedente_id);

        return ['data' => $nfse->load('eventos')];
    }

    public function store(Request $r, ?Nfse $original = null, ?Nfse $existing = null)
    {
        $projectId = app(ProjectAccess::class)->activeId($r);
        $d = $r->validate([
            'empresa_id' => 'required|exists:cedentes,id', 'serie_dps' => 'required|integer|between:1,49999', 'competencia' => 'required|date_format:Y-m-d',
            'tomador' => 'required|array', 'tomador.documento' => ['required', 'regex:/^(\d{11}|\d{14})$/'], 'tomador.nome' => 'required|string|max:150', 'tomador.email' => 'nullable|email', 'tomador.telefone' => 'nullable|string|max:20', 'tomador.logradouro' => 'required|string|max:255', 'tomador.numero' => 'required|string|max:60', 'tomador.complemento' => 'nullable|string|max:156', 'tomador.bairro' => 'required|string|max:60', 'tomador.codigo_municipio' => 'required|digits:7|exists:municipios,codigo_ibge', 'tomador.cep' => 'required|digits:8',
            'servico' => 'required|array', 'servico.descricao' => 'required|string|max:2000', 'servico.codigo_tributacao_nacional' => 'required|digits:6', 'servico.codigo_tributacao_municipal' => 'present|nullable|string|max:20', 'servico.codigo_nbs' => 'required|digits:9', 'servico.codigo_municipio_prestacao' => 'required|digits:7|exists:municipios,codigo_ibge',
            'valor_servico' => 'required|numeric|gt:0|max:9999999999999.99', 'iss_retido' => 'required|boolean',
            'ibs_cbs' => 'nullable|array', 'ibs_cbs.classificacao_tributaria' => 'required_with:ibs_cbs|digits:6', 'ibs_cbs.situacao_tributaria' => 'required_with:ibs_cbs|digits:3', 'ibs_cbs.indicador_operacao' => 'required_with:ibs_cbs|digits:6',
            'substituicao.codigo_motivo' => 'required_with:substituicao|in:01,02,03,04,05,99', 'substituicao.motivo' => 'required_with:substituicao|string|min:15|max:255',
        ]);
        app(ProjectAccess::class)->authorizeCedente($r, (int) $d['empresa_id'], 'write');
        $c = Cedente::with('fiscal')->findOrFail($d['empresa_id']);
        abort_unless($c->fiscal?->possuiCertificadoValido(), 422, 'Configure um certificado A1 válido para a empresa.');
        abort_unless($c->fiscal->codigo_municipio_ibge, 422, 'Configure o município fiscal da empresa.');
        if ($original) {
            app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $original->project_id, (int) $original->cedente_id, 'write');
            abort_unless($original->cedente_id === $c->id && $original->isAutorizada() && AmbienteNfse::paraNota($original, $c) === AmbienteNfse::paraCedente($c), 422, 'Substituição exige nota autorizada da mesma empresa e ambiente.');
            $r->validate(['substituicao' => 'required|array']);
            abort_if($original->nfseSubstituta()->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists(), 409, 'Já existe uma substituta preparada para essa nota.');
        }
        if ($existing) {
            app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $existing->project_id, (int) $existing->cedente_id, 'write');
            abort_unless(in_array($existing->status, ['pendente', 'rejeitada']) && $existing->cedente_id === $c->id && $existing->ambiente === AmbienteNfse::paraCedente($c) && (int) $existing->serie_dps === (int) $d['serie_dps'], 422, 'Repreparação exige DPS pendente ou rejeitada da mesma empresa, série e ambiente.');
        }
        $t = $d['tomador'];
        $s = $d['servico'];
        $i = $d['ibs_cbs'] ?? null;
        $end = $t['logradouro'].', '.$t['numero'].' - '.$t['bairro'].' - '.$t['cep'];
        $data = new DpsData(['documento' => $c->cnpj], new TomadorData($t['documento'], $t['nome'], $t['email'] ?? null, $t['telefone'] ?? null, $end, $t['logradouro'], $t['numero'], $t['complemento'] ?? null, $t['bairro'], $t['codigo_municipio'], $t['cep']), new ServicoData($s['descricao'], $s['codigo_tributacao_nacional'], $s['codigo_tributacao_municipal'] ?? '', $s['codigo_nbs'], $s['codigo_municipio_prestacao']), new ValoresData($d['valor_servico'], null, null, null, null, null, $d['iss_retido']), $i ? new IbsCbsData($i['classificacao_tributaria'], $i['situacao_tributaria'], $i['indicador_operacao']) : null);
        $n = DB::transaction(function () use ($c, $d, $data, $t, $s, $end, $original, $existing, $projectId) {
            $amb = AmbienteNfse::paraCedente($c);
            $filter = ['cedente_id' => $c->id, 'ambiente' => $amb, 'serie' => $d['serie_dps']];
            if (! $existing) {
                DB::table('nfse_dps_sequencias')->insertOrIgnore($filter + ['proximo_numero' => 1]);
                $seq = DB::table('nfse_dps_sequencias')->where($filter)->lockForUpdate()->first();
                DB::table('nfse_dps_sequencias')->where('id', $seq->id)->increment('proximo_numero');
            } else {
                $seq = (object) ['proximo_numero' => $existing->numero_dps];
            }
            $context = ['numero_dps' => (string) $seq->proximo_numero, 'serie_dps' => (string) $d['serie_dps'], 'competencia' => $d['competencia'], 'codigo_municipio_emitente' => $c->fiscal->codigo_municipio_ibge];
            if ($original) {
                $context['substituicao'] = $d['substituicao'] + ['chave' => $original->chave_acesso];
            }
            $payload = app(PrepararDpsAction::class)->execute($c, $data, $context);
            $xml = app(GerarXmlDpsAction::class)->execute($payload);
            $signed = app(AssinarXmlDpsAction::class)->execute($xml, $c);
            $attributes = ['project_id' => $projectId, 'cedente_id' => $c->id, 'substitui_nfse_id' => $original?->id, 'ambiente' => $amb, 'versao_schema' => config('nfse_nacional.versao_schema'), 'numero_dps' => $seq->proximo_numero, 'serie_dps' => $d['serie_dps'], 'competencia' => $d['competencia'], 'xml_dps' => $xml, 'xml_assinado' => $signed, 'prestador_cnpj' => $c->cnpj, 'prestador_razao_social' => $c->razao_social, 'prestador_inscricao_municipal' => $c->im, 'tomador_documento' => $t['documento'], 'tomador_nome' => $t['nome'], 'tomador_email' => $t['email'] ?? null, 'tomador_telefone' => $t['telefone'] ?? null, 'tomador_endereco' => $end, 'descricao_servico' => $s['descricao'], 'codigo_tributacao_nacional' => $s['codigo_tributacao_nacional'], 'codigo_tributacao_municipal' => $s['codigo_tributacao_municipal'], 'codigo_nbs' => $s['codigo_nbs'], 'codigo_municipio_prestacao' => $s['codigo_municipio_prestacao'], 'valor_servico' => $d['valor_servico'], 'iss_retido' => $d['iss_retido'], 'status' => 'pendente', 'mensagens_erro' => null];
            if ($existing) {
                unset($attributes['substitui_nfse_id']);
                $existing->fill($attributes)->save();

                return $existing->fresh();
            }

            return Nfse::create($attributes);
        });

        return response()->json(['data' => $n], $existing ? 200 : 201);
    }

    private function substituida(Nfse $n): Nfse
    {
        if ($n->isAutorizada() && $n->substitui_nfse_id) {
            $n->nfseSubstituida()->update(['status' => Nfse::STATUS_SUBSTITUIDA]);
        }

        return $n;
    }

    public function update(Nfse $nfse, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');

        return $this->store($r, $nfse->nfseSubstituida, $nfse);
    }

    public function transmitir(Nfse $nfse)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');

        return ['data' => $this->substituida(app(EnviarDpsAction::class)->execute($nfse, $nfse->cedente))];
    }

    public function consultar(Nfse $nfse)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');
        if (! $nfse->chave_acesso) {
            $id = app(NfseXmlMetadataExtractor::class)->extractDpsId($nfse->xml_assinado);
            abort_unless($id, 422, 'DPS assinada indisponível.');
            $result = NotaNacionalApiClient::forCedente($nfse->cedente, app(Factory::class), AmbienteNfse::paraNota($nfse, $nfse->cedente))->getSefin('/dps/'.rawurlencode($id));
            $key = $result['chaveAcesso'] ?? $result['ChaveAcesso'] ?? data_get($result, 'Lote.0.ChaveAcesso');
            abort_unless(is_string($key) && preg_match('/^\d{50}$/D', $key), 409, 'A SEFIN ainda não retornou chave para esta DPS.');
            $nfse->update(['chave_acesso' => $key]);
        }

        return ['data' => $this->substituida(app(ConsultarNotaAction::class)->execute($nfse->chave_acesso))];
    }

    public function cancelar(Nfse $nfse, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');
        $d = $r->validate(['motivo' => 'required|string|min:15|max:255', 'codigo_motivo' => 'required|in:1,2,9']);

        return ['data' => app(CancelarNfseAction::class)->execute($nfse, $r->user(), $d['motivo'], $d['codigo_motivo'], $nfse->cedente)];
    }

    public function substituir(Nfse $nfse, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');

        return $this->store($r, $nfse);
    }

    public function xml(Nfse $nfse, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfse->project_id, (int) $nfse->cedente_id);
        $r->validate(['tipo' => 'sometimes|in:nfse,dps,assinado']);
        $field = match ($r->query('tipo', 'nfse')) {
            'dps' => 'xml_dps','assinado' => 'xml_assinado',default => 'xml_nfse'
        };
        abort_unless($nfse->$field, 404, 'XML não disponível.');

        return response($nfse->$field)->header('Content-Type', 'application/xml');
    }

    public function danfse(Nfse $nfse)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfse->project_id, (int) $nfse->cedente_id);
        abort_unless(in_array($nfse->status, ['autorizada', 'cancelada', 'substituida']), 409, 'Nota ainda não autorizada.');

        return response(app(DanfsePdfGenerator::class)->generate($nfse))->header('Content-Type', 'application/pdf');
    }
}
