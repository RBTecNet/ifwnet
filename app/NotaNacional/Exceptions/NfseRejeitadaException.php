<?php

namespace App\NotaNacional\Exceptions;

/**
 * A SEFIN rejeitou a DPS por erro de validação. Erro PERMANENTE: reenviar o mesmo payload
 * produzirá a mesma rejeição. O item deve ir para FALHA imediata, sem retry.
 */
class NfseRejeitadaException extends NfseException
{
    public function ehPermanente(): bool
    {
        return true;
    }
}
