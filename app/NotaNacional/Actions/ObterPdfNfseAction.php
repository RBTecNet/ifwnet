<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\Support\DanfsePdfGenerator;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ObterPdfNfseAction
{
    public function __construct(
        private readonly DanfsePdfGenerator $danfsePdfGenerator,
    ) {}

    public function execute(string $chaveAcesso, ?Cedente $cedente = null): string
    {
        $disk = Storage::disk('local');
        $diretorio = 'nfse';
        $caminhoRelativo = $diretorio.'/'.$chaveAcesso.'.pdf';

        $nfse = Nfse::query()
            ->with(['cedente'])
            ->where('chave_acesso', $chaveAcesso)
            ->first();

        if ($disk->exists($caminhoRelativo) && (! $nfse instanceof Nfse || $nfse->isAutorizada())) {
            return $disk->path($caminhoRelativo);
        }

        if (! $nfse instanceof Nfse) {
            throw new RuntimeException('NFS-e autorizada não encontrada na base local para gerar o DANFSe.');
        }

        if (! $nfse->isAutorizada() && ! $nfse->isCancelada() && ! $nfse->isSubstituida()) {
            throw new RuntimeException('A NFS-e ainda não está autorizada para gerar o DANFSe.');
        }

        $disk->makeDirectory($diretorio);

        $pdf = $this->danfsePdfGenerator->generate($nfse);
        $disk->put($caminhoRelativo, $pdf);

        return $disk->path($caminhoRelativo);
    }
}
