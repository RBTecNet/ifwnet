<?php

namespace App\NotaFiscal\Services;

use App\Models\Nfe;
use Illuminate\Support\Facades\Storage;

/**
 * Guarda os XMLs das notas.
 *
 * A lei obriga a manter o arquivo autorizado por 5 anos, entao ele nao pode viver so no banco:
 * fica em disco, organizado por empresa, ambiente e mes, com a chave no nome — do jeito que o
 * contador espera receber.
 */
class NfeXmlStorage
{
    private const DISCO = 'local';

    public function guardarNota(Nfe $nfe, string $xml): string
    {
        $caminho = $this->caminhoDaNota($nfe);

        Storage::disk(self::DISCO)->put($caminho, $xml);

        return $caminho;
    }

    public function guardarEvento(Nfe $nfe, string $tipo, int $sequencia, string $xml): string
    {
        $pasta = $this->pasta($nfe);
        $chave = $nfe->chave_acesso ?? (string) $nfe->id;

        $caminho = "{$pasta}/eventos/{$chave}-{$tipo}-{$sequencia}.xml";

        Storage::disk(self::DISCO)->put($caminho, $xml);

        return $caminho;
    }

    public function ler(?string $caminho): ?string
    {
        if (blank($caminho) || ! Storage::disk(self::DISCO)->exists($caminho)) {
            return null;
        }

        return Storage::disk(self::DISCO)->get($caminho);
    }

    public function existe(?string $caminho): bool
    {
        return filled($caminho) && Storage::disk(self::DISCO)->exists($caminho);
    }

    private function caminhoDaNota(Nfe $nfe): string
    {
        $chave = $nfe->chave_acesso ?? "rascunho-{$nfe->id}";

        return $this->pasta($nfe)."/{$chave}.xml";
    }

    private function pasta(Nfe $nfe): string
    {
        $mes = ($nfe->created_at ?? now())->format('Y-m');

        return "nfe/{$nfe->cedente_id}/{$nfe->ambiente->value}/{$mes}";
    }
}
