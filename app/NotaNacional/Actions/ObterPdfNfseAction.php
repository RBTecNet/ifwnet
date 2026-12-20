<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\Support\DanfsePdfGenerator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ObterPdfNfseAction
{
    public function __construct(
        private readonly DanfsePdfGenerator $danfsePdfGenerator,
    ) {}

    public function execute(string $chaveAcesso, ?Cedente $cedente = null): string
    {
        $disk = Storage::disk('local');
        $nfse = Nfse::query()
            ->with(['cedente'])
            ->where('chave_acesso', $chaveAcesso)
            ->first();

        if (! $nfse instanceof Nfse) {
            $caminhoLegado = 'nfse/'.$chaveAcesso.'.pdf';
            if ($disk->exists($caminhoLegado)) {
                return $disk->path($caminhoLegado);
            }

            throw new RuntimeException('NFS-e autorizada não encontrada na base local para gerar o DANFSe.');
        }

        if (! $nfse->isAutorizada() && ! $nfse->isCancelada() && ! $nfse->isSubstituida()) {
            throw new RuntimeException('A NFS-e ainda não está autorizada para gerar o DANFSe.');
        }

        $versaoXml = hash('sha256', (string) $nfse->xml_nfse);
        $caminhoRelativo = "nfse/nt008-v10301/{$chaveAcesso}-{$nfse->status}-{$versaoXml}.pdf";
        if (filled($nfse->xml_nfse) && $disk->exists($caminhoRelativo)) {
            return $disk->path($caminhoRelativo);
        }

        $pdf = $this->danfsePdfGenerator->generate($nfse);
        $temporario = $caminhoRelativo.'.'.Str::uuid().'.tmp';
        try {
            if (! $disk->put($temporario, $pdf) || ! $disk->move($temporario, $caminhoRelativo)) {
                throw new RuntimeException('Não foi possível salvar o DANFSe.');
            }
        } finally {
            $disk->delete($temporario);
        }

        return $disk->path($caminhoRelativo);
    }
}
