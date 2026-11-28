<?php

namespace App\NotaFiscal\Exceptions;

use App\NotaFiscal\DTO\PendenciaCadastro;
use RuntimeException;

/**
 * A nota nao passou no checklist: falta dado no cadastro, ou o cenario esta fora do que o
 * modulo sabe calcular.
 *
 * Bloquear aqui e de proposito. Emitir uma nota com imposto errado custa muito mais caro do que
 * nao emitir.
 */
class NfeNaoPodeSerEmitidaException extends RuntimeException
{
    /**
     * @param  array<int, PendenciaCadastro>  $pendencias
     */
    public function __construct(public readonly array $pendencias)
    {
        $mensagens = array_map(fn (PendenciaCadastro $pendencia) => $pendencia->mensagem, $pendencias);

        parent::__construct(implode(' ', $mensagens));
    }
}
