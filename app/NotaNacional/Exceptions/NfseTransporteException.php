<?php

namespace App\NotaNacional\Exceptions;

/**
 * Falha transitória de transporte/servidor (timeout, conexão, 5xx). Erro TRANSITÓRIO: pode ser
 * re-tentado com backoff.
 */
class NfseTransporteException extends NfseException
{
    public function ehPermanente(): bool
    {
        return false;
    }
}
