<?php

namespace App\Services\Fiscal;

use App\Models\Cedente;

class HabilitacaoNsuService
{
    public function habilitada(Cedente $c, string $tipo): bool
    {
        return (bool) ($tipo === 'nfe' ? $c->nfe_nsu_habilitado : $c->nsu_habilitado);
    }
}
