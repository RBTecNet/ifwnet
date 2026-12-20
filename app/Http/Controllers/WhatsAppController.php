<?php

namespace App\Http\Controllers;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\Nfse;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\DanfeGenerator;
use App\NotaNacional\Support\DanfsePdfGenerator;
use App\Services\Projects\ProjectAccess;
use App\Services\WuzApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppController extends Controller
{
    private const TELEFONE = 'required|string|regex:/^[1-9][0-9]{7,14}$/D';

    public function __construct(private readonly WuzApiClient $cliente) {}

    public function status(): JsonResponse
    {
        return response()->json(['data' => $this->cliente->status()]);
    }

    public function conectar(): JsonResponse
    {
        $this->cliente->conectar();

        return response()->json(['data' => ['conexao_solicitada' => true]]);
    }

    public function qr(): JsonResponse
    {
        return response()->json(['data' => ['qr_code' => $this->cliente->qr()]])->header('Cache-Control', 'private, no-store');
    }

    public function mensagem(Request $request): JsonResponse
    {
        $dados = $request->validate(['telefone' => self::TELEFONE, 'mensagem' => 'required|string|max:4096']);
        $id = $this->cliente->mensagem($dados['telefone'], $dados['mensagem']);

        return response()->json(['data' => ['id' => $id]]);
    }

    public function nfe(Request $request, Nfe $nfe, DanfeGenerator $danfe, NfeXmlStorage $xmls): JsonResponse
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($request, (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        $dados = $this->validarDocumento($request);
        if ($nfe->status !== NfeStatus::Autorizada || blank($nfe->chave_acesso)) {
            return response()->json(['message' => 'A nota precisa estar autorizada.'], 409);
        }
        $arquivo = $dados['formato'] === 'pdf' ? $danfe->gerar($nfe) : $xmls->ler($nfe->xml_path);

        return $this->enviar($dados, $nfe->modelo === 65 ? 'nfce' : 'nfe', $nfe->chave_acesso, $arquivo);
    }

    public function nfse(Request $request, Nfse $nfse, DanfsePdfGenerator $danfse): JsonResponse
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($request, (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');
        $dados = $this->validarDocumento($request);
        if (! $nfse->isAutorizada() || blank($nfse->chave_acesso) || blank($nfse->xml_nfse)) {
            return response()->json(['message' => 'NFS-e sem XML autorizado.'], 409);
        }
        $arquivo = $dados['formato'] === 'pdf' ? $danfse->generate($nfse) : $nfse->xml_nfse;

        return $this->enviar($dados, 'nfse', $nfse->chave_acesso, $arquivo);
    }

    /** @return array{telefone: string, formato: string, legenda?: ?string} */
    private function validarDocumento(Request $request): array
    {
        return $request->validate([
            'telefone' => self::TELEFONE,
            'formato' => 'required|in:pdf,xml',
            'legenda' => 'nullable|string|max:1024',
        ]);
    }

    /** @param array{telefone: string, formato: string, legenda?: ?string} $dados */
    private function enviar(array $dados, string $tipo, string $chave, ?string $arquivo): JsonResponse
    {
        abort_if(blank($arquivo), 404, 'Arquivo fiscal indisponível.');
        $id = $this->cliente->documento($dados['telefone'], $dados['legenda'] ?? '', "{$tipo}-{$chave}.{$dados['formato']}", $arquivo);

        return response()->json(['data' => ['id' => $id]]);
    }
}
