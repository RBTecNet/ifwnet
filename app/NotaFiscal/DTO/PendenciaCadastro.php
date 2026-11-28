<?php

namespace App\NotaFiscal\DTO;

/**
 * Uma coisa que falta para a nota poder ser emitida, dita em portugues simples.
 *
 * A tela transforma isto num aviso com botao: o usuario clica, corrige o cadastro e volta —
 * ele nunca ve o nome tecnico do campo da nota fiscal.
 */
readonly class PendenciaCadastro
{
    public function __construct(
        /** @var 'cedente'|'cliente'|'produto'|'configuracao' */
        public string $alvo,
        /** Id do registro a corrigir (null quando a pendencia e da configuracao). */
        public ?int $alvoId,
        /** O que falta, na lingua do usuario. Ex.: "Falta o CEP do endereço". */
        public string $mensagem,
        /** Texto do botao que leva a correcao. Ex.: "Completar cadastro do cliente". */
        public string $acao,
        /** Nome do registro, para a tela dizer de quem e a pendencia. */
        public ?string $nomeAlvo = null,
    ) {}

    /**
     * @return array{alvo:string, alvo_id:?int, mensagem:string, acao:string, nome_alvo:?string}
     */
    public function toArray(): array
    {
        return [
            'alvo' => $this->alvo,
            'alvo_id' => $this->alvoId,
            'mensagem' => $this->mensagem,
            'acao' => $this->acao,
            'nome_alvo' => $this->nomeAlvo,
        ];
    }
}
