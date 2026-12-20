<?php

namespace App\Http\Controllers;

use App\Models\Cedente;
use App\Models\NfeNsuSincronizacao;
use App\Models\NfeRecebida;
use App\Models\NfseRecebida;
use App\Models\NsuSincronizacao;
use App\NotaFiscal\Actions\SincronizarNfesRecebidasAction;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\DanfeGenerator;
use App\NotaNacional\Actions\DistribuirDfeNsuAction;
use App\NotaNacional\Actions\GerarDanfseRecebidaAction;
use App\Services\Fiscal\HabilitacaoNsuService;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NsuController
{
    public function inbox(Cedente $empresa, string $tipo, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id);
        $this->type($tipo);

        return DB::table('dfe_inbox')->where('cedente_id', $empresa->id)->where('tipo', $tipo)->select('id', 'cedente_id', 'tipo', 'ambiente', 'nsu', 'created_at')->orderByDesc('nsu')->paginate(20);
    }

    public function envelope(int $id, Request $r)
    {
        $row = DB::table('dfe_inbox')->find($id);
        abort_unless($row, 404);
        app(ProjectAccess::class)->authorizeCedente($r, (int) $row->cedente_id);
        $data = decrypt($row->conteudo);

        return response($data)->header('Content-Type', $row->tipo === 'nfe' ? 'application/xml' : 'application/json');
    }

    public function status(Cedente $empresa, string $tipo, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id);
        $this->type($tipo);
        $m = $tipo === 'nfe' ? NfeNsuSincronizacao::class : NsuSincronizacao::class;

        return ['data' => $m::where('cedente_id', $empresa->id)->first()];
    }

    private function type(string $tipo): void
    {
        abort_unless(in_array($tipo, ['nfe', 'nfse']), 404);
    }

    public function sincronizar(Cedente $empresa, string $tipo, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, 'write');
        $this->type($tipo);
        abort_unless(app(HabilitacaoNsuService::class)->habilitada($empresa, $tipo), 422, 'Habilite NSU para este tipo no cadastro da empresa.');
        abort_unless($empresa->fiscal?->possuiCertificadoValido(), 422, 'Configure um certificado A1 válido.');
        if ($tipo === 'nfe') {
            abort_unless($empresa->configuracaoNfe, 422, 'Configure a NF-e da empresa.');
            app(SincronizarNfesRecebidasAction::class)->execute($empresa);
        } else {
            app(DistribuirDfeNsuAction::class)->execute($empresa);
        }

        return $this->status($empresa, $tipo, $r);
    }

    public function recebidas(Cedente $empresa, string $tipo, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id);
        $this->type($tipo);
        $m = $tipo === 'nfe' ? NfeRecebida::class : NfseRecebida::class;

        return $m::where('cedente_id', $empresa->id)->orderByDesc('nsu')->paginate(20);
    }

    public function documento(string $tipo, int $id, ?string $formato = null)
    {
        $this->type($tipo);
        $n = ($tipo === 'nfe' ? NfeRecebida::class : NfseRecebida::class)::findOrFail($id);
        app(ProjectAccess::class)->authorizeCedente(request(), (int) $n->cedente_id);
        if (! $formato) {
            return ['data' => $n->load('eventos')];
        }
        if ($formato === 'xml') {
            $xml = $tipo === 'nfe' ? app(NfeXmlStorage::class)->ler($n->xml_path) : $n->xml;
            abort_unless($xml, 404);

            return response($xml)->header('Content-Type', 'application/xml');
        }
        if ($formato === 'pdf') {
            $pdf = $tipo === 'nfe' ? app(DanfeGenerator::class)->gerarDeCaminho($n->xml_path) : app(GerarDanfseRecebidaAction::class)->execute($n);

            return response($pdf)->header('Content-Type', 'application/pdf');
        }
        abort(404);
    }
}
