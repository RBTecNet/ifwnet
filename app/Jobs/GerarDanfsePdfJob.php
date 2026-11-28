<?php

namespace App\Jobs;

use App\Models\Nfse;
use App\NotaNacional\Actions\ObterPdfNfseAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GerarDanfsePdfJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $nfseId) {}

    public function handle(): void
    {
        $n = Nfse::findOrFail($this->nfseId);
        app(ObterPdfNfseAction::class)->execute($n->chave_acesso, $n->cedente);
    }
}
