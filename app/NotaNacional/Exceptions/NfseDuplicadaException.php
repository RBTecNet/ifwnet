<?php

namespace App\NotaNacional\Exceptions;

/**
 * A SEFIN respondeu E0014 (DPS duplicada): a nota provavelmente já existe. Não é uma falha comum
 * — exige reconciliação idempotente (consulta), nunca reemissão. Ver ReconciliarDpsDuplicadaAction.
 */
class NfseDuplicadaException extends NfseException
{
    public function ehPermanente(): bool
    {
        return true;
    }
}
