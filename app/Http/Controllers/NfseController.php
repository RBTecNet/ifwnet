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
use Illuminate\Http\JsonResponse;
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

    public function store(Request $r, ?string $versao = null): JsonResponse
    {
        return $this->preparar($r, $versao);
    }

    private function preparar(Request $r, ?string $versao, ?Nfse $original = null, ?Nfse $existing = null): JsonResponse
    {
        $projectId = app(ProjectAccess::class)->activeId($r);
        $d = $r->validate([
            'empresa_id' => 'required|exists:cedentes,id', 'serie_dps' => 'required|integer|between:1,49999', 'competencia' => 'required|date_format:Y-m-d',
            ...$this->regrasParticipante('tomador'),
            ...$this->regrasParticipante('destinatario'),
            'servico' => 'required|array',
            'servico.descricao' => 'required|string|max:2000',
            'servico.codigo_tributacao_nacional' => 'required|digits:6',
            'servico.codigo_tributacao_municipal' => 'nullable|digits:3',
            'servico.codigo_nbs' => 'required|digits:9',
            'servico.codigo_municipio_prestacao' => 'required|digits:7|exists:municipios,codigo_ibge',
            'servico.tributacao_issqn' => 'nullable|in:1,3,4',
            'servico.pais_resultado' => 'nullable|regex:/^[A-Z]{2}$/D',
            'servico.comercio_exterior' => 'nullable|array|min:1',
            'servico.evento' => 'nullable|array|min:1',
            'servico.obra' => 'nullable|array|min:1',
            'servico.informacoes_complementares' => 'nullable|array|min:1',
            'valor_servico' => 'required|numeric|decimal:0,2|gt:0|max:9999999999999.99',
            'iss_retido' => 'required|boolean',
            'ajuste_base_calculo' => 'nullable|array|min:1',
            'descontos' => 'nullable|array:vDescIncond,vDescCond|min:1',
            'tributos_federais' => 'nullable|array|min:1',
            'tributos_aproximados' => 'nullable|array|min:1',
            'ibs_cbs' => 'nullable|array:classificacao_tributaria,situacao_tributaria,indicador_operacao,consumo_pessoal,imovel,bens_moveis,condominios,tributacao|min:1',
            'ibs_cbs.classificacao_tributaria' => 'required_with:ibs_cbs|digits:6',
            'ibs_cbs.situacao_tributaria' => 'required_with:ibs_cbs|digits:3',
            'ibs_cbs.indicador_operacao' => 'nullable|digits:6',
            'ibs_cbs.consumo_pessoal' => 'nullable|in:0,1',
            'ibs_cbs.imovel' => 'nullable|array|min:1',
            'ibs_cbs.imovel.cMun' => 'sometimes|digits:7|exists:municipios,codigo_ibge',
            'ibs_cbs.bens_moveis' => 'nullable|array|list|min:1|max:1000',
            'ibs_cbs.condominios' => 'nullable|array|min:1',
            'ibs_cbs.tributacao' => 'nullable|array|min:1',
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
        $tomador = $this->participante($t);
        $end = $tomador->endereco;
        $data = new DpsData(
            prestador: ['documento' => $c->cnpj],
            tomador: $tomador,
            servico: new ServicoData($s['descricao'], $s['codigo_tributacao_nacional'], $s['codigo_tributacao_municipal'] ?? '', $s['codigo_nbs'], $s['codigo_municipio_prestacao']),
            valores: new ValoresData($d['valor_servico'], null, null, null, null, null, $d['iss_retido']),
            ibsCbs: $i ? new IbsCbsData($i['classificacao_tributaria'], $i['situacao_tributaria'], $i['indicador_operacao'] ?? null) : null,
            destinatario: isset($d['destinatario']) ? $this->participante($d['destinatario']) : null,
            grupos: [
                'tribISSQN' => $s['tributacao_issqn'] ?? null,
                'cPaisResult' => $s['pais_resultado'] ?? null,
                'comExt' => $s['comercio_exterior'] ?? null,
                'atvEvento' => $s['evento'] ?? null,
                'obra' => $s['obra'] ?? null,
                'infoCompl' => $s['informacoes_complementares'] ?? null,
                'vAjusteBC' => $d['ajuste_base_calculo'] ?? null,
                'vDescCondIncond' => $d['descontos'] ?? null,
                'tribFed' => $d['tributos_federais'] ?? null,
                'totTrib' => $d['tributos_aproximados'] ?? null,
                'indFinal' => $i['consumo_pessoal'] ?? null,
                'imovel' => $i['imovel'] ?? null,
                'bensMoveis' => $i['bens_moveis'] ?? null,
                'condominios' => $i['condominios'] ?? null,
                'gIBSCBS' => $i['tributacao'] ?? null,
            ],
        );
        $n = DB::transaction(function () use ($c, $d, $data, $t, $s, $end, $original, $existing, $versao, $projectId) {
            $amb = AmbienteNfse::paraCedente($c);
            $filter = ['cedente_id' => $c->id, 'ambiente' => $amb, 'serie' => $d['serie_dps']];
            if (! $existing) {
                DB::table('nfse_dps_sequencias')->insertOrIgnore($filter + ['proximo_numero' => 1]);
                $seq = DB::table('nfse_dps_sequencias')->where($filter)->lockForUpdate()->first();
                DB::table('nfse_dps_sequencias')->where('id', $seq->id)->increment('proximo_numero');
            } else {
                $seq = (object) ['proximo_numero' => $existing->numero_dps];
            }
            $context = ['versao' => $versao, 'numero_dps' => (string) $seq->proximo_numero, 'serie_dps' => (string) $d['serie_dps'], 'competencia' => $d['competencia'], 'codigo_municipio_emitente' => $c->fiscal->codigo_municipio_ibge];
            if ($original) {
                $context['substituicao'] = ['chave' => $original->chave_acesso] + $d['substituicao'];
            }
            $payload = app(PrepararDpsAction::class)->execute($c, $data, $context);
            $xml = app(GerarXmlDpsAction::class)->execute($payload);
            $signed = app(AssinarXmlDpsAction::class)->execute($xml, $c);
            $attributes = [
                'project_id' => $projectId,
                'cedente_id' => $c->id,
                'substitui_nfse_id' => $original?->id,
                'ambiente' => $amb,
                'versao_schema' => $payload['DPS']['versao'],
                'numero_dps' => $seq->proximo_numero,
                'serie_dps' => $d['serie_dps'],
                'competencia' => $d['competencia'],
                'xml_dps' => $xml,
                'xml_assinado' => $signed,
                'prestador_cnpj' => $c->cnpj,
                'prestador_razao_social' => $c->razao_social,
                'prestador_inscricao_municipal' => $c->im,
                'tomador_documento' => $t['documento'],
                'tomador_nome' => $t['nome'],
                'tomador_email' => $t['email'] ?? null,
                'tomador_telefone' => $t['telefone'] ?? null,
                'tomador_endereco' => $end,
                'descricao_servico' => $s['descricao'],
                'codigo_tributacao_nacional' => $s['codigo_tributacao_nacional'],
                'codigo_tributacao_municipal' => $s['codigo_tributacao_municipal'] ?? null,
                'codigo_nbs' => $s['codigo_nbs'],
                'codigo_municipio_prestacao' => $s['codigo_municipio_prestacao'],
                'valor_servico' => $d['valor_servico'],
                'iss_retido' => $d['iss_retido'],
                'status' => 'pendente',
                'mensagens_erro' => null,
            ];
            if ($existing) {
                unset($attributes['substitui_nfse_id']);
                $existing->fill($attributes)->save();

                return $existing->fresh();
            }

            return Nfse::create($attributes);
        });

        return response()->json(['data' => $n], $existing ? 200 : 201);
    }

    /** @return array<string, string|list<string>> */
    private function regrasParticipante(string $grupo): array
    {
        $obrigatorio = $grupo === 'tomador' ? 'required' : 'required_with:destinatario';

        return [
            $grupo => ($grupo === 'tomador' ? 'required' : 'nullable').'|array|min:1',
            "$grupo.documento" => [$obrigatorio, 'regex:/^([0-9]{11}|[A-Z0-9]{12}[0-9]{2})$/D'],
            "$grupo.nome" => $obrigatorio.'|string|max:150',
            "$grupo.email" => 'nullable|email|max:80',
            "$grupo.telefone" => 'nullable|string|max:20',
            "$grupo.logradouro" => $obrigatorio.'|string|max:255',
            "$grupo.numero" => [$obrigatorio, 'string', 'max:60', 'regex:/^(\d+|S\/?N)$/iD'],
            "$grupo.complemento" => 'nullable|string|max:156',
            "$grupo.bairro" => $obrigatorio.'|string|max:60',
            "$grupo.codigo_municipio" => $obrigatorio.'|digits:7|exists:municipios,codigo_ibge',
            "$grupo.cep" => $obrigatorio.'|digits:8',
        ];
    }

    /** @param array<string, string> $dados */
    private function participante(array $dados): TomadorData
    {
        return new TomadorData(
            $dados['documento'], $dados['nome'], $dados['email'] ?? null, $dados['telefone'] ?? null,
            $dados['logradouro'].', '.$dados['numero'].' - '.$dados['bairro'].' - '.$dados['cep'],
            $dados['logradouro'], $dados['numero'], $dados['complemento'] ?? null, $dados['bairro'],
            $dados['codigo_municipio'], $dados['cep'],
        );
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

        return $this->preparar($r, $nfse->versao_schema ?? '1.01', $nfse->nfseSubstituida, $nfse);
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
            $result = NotaNacionalApiClient::forCedente($nfse->cedente, app(Factory::class), AmbienteNfse::paraNota($nfse, $nfse->cedente), $nfse->versao_schema ?? '1.01')->getSefin('/dps/'.rawurlencode($id));
            $key = $result['chaveAcesso'] ?? $result['ChaveAcesso'] ?? data_get($result, 'Lote.0.ChaveAcesso');
            abort_unless(is_string($key) && NfseXmlMetadataExtractor::chaveValida($key), 409, 'A SEFIN ainda não retornou chave para esta DPS.');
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

        return $this->preparar($r, $nfse->versao_schema ?? '1.01', $nfse);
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
