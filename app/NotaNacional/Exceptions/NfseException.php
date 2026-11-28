<?php

namespace App\NotaNacional\Exceptions;

use RuntimeException;

/**
 * Exceção base do domínio de emissão de NFS-e Nacional.
 *
 * As subclasses permitem que o job classifique a falha (permanente x transitória x duplicada)
 * sem depender de inspeção frágil de mensagens de texto.
 */
abstract class NfseException extends RuntimeException
{
    /**
     * Indica se a falha é permanente (não deve ser re-tentada automaticamente).
     */
    abstract public function ehPermanente(): bool;
}
