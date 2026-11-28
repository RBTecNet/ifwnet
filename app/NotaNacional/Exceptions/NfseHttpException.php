<?php

namespace App\NotaNacional\Exceptions;

use RuntimeException;
use Throwable;

class NfseHttpException extends RuntimeException
{
    public function __construct(
        string $mensagem,
        private readonly int $statusHttp,
        private readonly string $corpoResposta,
        ?Throwable $previous = null,
    ) {
        parent::__construct($mensagem, previous: $previous);
    }

    public function statusHttp(): int
    {
        return $this->statusHttp;
    }

    public function corpoResposta(): string
    {
        return $this->corpoResposta;
    }
}
