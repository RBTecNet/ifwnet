<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Nfse;
use App\Models\NfseEvento;
use App\Models\User;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\Support\AmbienteNfse;
use DOMDocument;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CancelarNfseAction
{
    public function __construct(private readonly Factory $http, private readonly AssinarXmlDpsAction $assinar) {}

    public function execute(Nfse $nfse, User $user, string $motivo, string $codigoMotivo = '9', ?Cedente $cedente = null): NfseEvento
    {
        $nfse->loadMissing('cedente.fiscal');

        $cedente ??= $nfse->cedente;
        if (! $nfse->isAutorizada() || blank($nfse->chave_acesso) || $cedente === null || $cedente->tenant_id !== $nfse->tenant_id) {
            throw new RuntimeException('Somente NFS-e autorizada, com empresa emitente identificada e chave de acesso pode ser cancelada.');
        }

        $existente = $nfse->eventos()->where('tipo', 'cancelamento')->where('status', 'processando')->first();
        if ($existente !== null) {
            return $existente;
        }

        $xml = $this->assinar->execute($this->xmlPedido($nfse, $motivo, $codigoMotivo, $cedente), $cedente, 'infPedReg');
        $evento = NfseEvento::query()->create([
            'nfse_id' => $nfse->id, 'user_id' => $user->id, 'tipo' => 'cancelamento', 'status' => 'processando',
            'motivo_codigo' => $codigoMotivo, 'motivo' => $motivo, 'xml_pedido' => $xml,
        ]);

        try {
            $retorno = NotaNacionalApiClient::forCedente($cedente, $this->http, AmbienteNfse::paraNota($nfse, $cedente), $nfse->versao_schema ?? '1.01')->postSefin(
                '/nfse/'.$nfse->chave_acesso.'/eventos',
                ['pedidoRegistroEventoXmlGZipB64' => base64_encode(gzencode($xml, 9))],
            );
            $xmlEvento = $this->descompactar($retorno['eventoXmlGZipB64'] ?? null);
            $documento = new DOMDocument;
            if ($xmlEvento === null || ! @$documento->loadXML($xmlEvento, LIBXML_NONET) || $documento->documentElement?->localName !== 'evento' || ! empty($retorno['erros'])) {
                throw new RuntimeException('A NFS-e Nacional não confirmou o cancelamento com um evento válido. '.json_encode($retorno['erros'] ?? [], JSON_UNESCAPED_UNICODE));
            }
        } catch (\Throwable $e) {
            $evento->update(['status' => 'falha', 'retorno' => ['erro' => $e->getMessage()]]);
            throw $e;
        }

        DB::transaction(function () use ($nfse, $evento, $retorno, $xmlEvento): void {
            $evento->update(['status' => 'concluido', 'retorno' => $retorno, 'xml_evento' => $xmlEvento]);
            $nfse->update(['status' => Nfse::STATUS_CANCELADA, 'cobranca_id' => null]);
        });

        return $evento->fresh();
    }

    private function xmlPedido(Nfse $nfse, string $motivo, string $codigoMotivo, Cedente $cedente): string
    {
        $chave = (string) $nfse->chave_acesso;
        $documento = preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $nfse->prestador_cnpj));
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS('http://www.sped.fazenda.gov.br/nfse', 'pedRegEvento');
        $root->setAttribute('versao', $nfse->versao_schema ?? '1.01');
        $document->appendChild($root);
        $info = $document->createElementNS($root->namespaceURI, 'infPedReg');
        $info->setAttribute('Id', 'PRE'.$chave.'101101');
        $root->appendChild($info);
        foreach (['tpAmb' => AmbienteNfse::paraNota($nfse, $cedente) === 'producao' ? '1' : '2', 'verAplic' => 'Cronus', 'dhEvento' => now()->toIso8601String(), 'CNPJAutor' => $documento, 'chNFSe' => $chave] as $nome => $valor) {
            $info->appendChild($document->createElementNS($root->namespaceURI, $nome, $valor));
        }
        $evento = $document->createElementNS($root->namespaceURI, 'e101101');
        $info->appendChild($evento);
        foreach (['xDesc' => 'Cancelamento de NFS-e', 'cMotivo' => $codigoMotivo, 'xMotivo' => $motivo] as $nome => $valor) {
            $campo = $document->createElementNS($root->namespaceURI, $nome);
            $campo->appendChild($document->createTextNode($valor));
            $evento->appendChild($campo);
        }

        return (string) $document->saveXML();
    }

    private function descompactar(mixed $valor): ?string
    {
        $d = is_string($valor) ? base64_decode($valor, true) : false;
        $x = $d === false ? false : gzdecode($d);

        return $x === false ? null : $x;
    }
}
