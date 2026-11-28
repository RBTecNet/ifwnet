<?php

namespace App\NotaNacional\Actions;

use App\Models\NfseRecebida;
use App\NotaNacional\Support\DanfseDataFactory;
use App\NotaNacional\Support\DanfsePdfGenerator;

/**
 * Gera o DANFSe (binário PDF) de uma NFS-e recebida via NSU, sempre com a situação corrente
 * (D5): uma nota cancelada gera um único PDF, com tarja.
 */
class GerarDanfseRecebidaAction
{
    public function __construct(
        private readonly DanfseDataFactory $factory,
        private readonly DanfsePdfGenerator $generator,
    ) {}

    public function execute(NfseRecebida $nota): string
    {
        return $this->generator->generateFromData($this->factory->fromNfseRecebida($nota));
    }
}
