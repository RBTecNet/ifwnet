<?php

namespace App\Enums\Fiscal;

/**
 * A resposta que a empresa dá à Receita sobre uma nota emitida contra ela.
 *
 * Existe por um motivo concreto: se alguém emitir uma nota falsa contra o seu CNPJ, a
 * manifestação é como você avisa a Receita de que não reconhece aquela compra. Ficar calado
 * pode ser lido como aceitação.
 */
enum ManifestacaoDestinatario: string
{
    case Ciencia = '210210';
    case Confirmacao = '210200';
    case Desconhecimento = '210220';
    case NaoRealizada = '210240';

    /**
     * O que o usuario ve no botao.
     */
    public function label(): string
    {
        return match ($this) {
            self::Ciencia => 'Estou ciente desta compra',
            self::Confirmacao => 'Confirmo esta compra',
            self::Desconhecimento => 'Não conheço esta compra',
            self::NaoRealizada => 'A compra não aconteceu',
        };
    }

    /**
     * A consequencia da escolha, em uma linha. Isto importa: "não conheço" e uma acusacao formal
     * de nota indevida, e o usuario precisa saber disso antes de clicar.
     */
    public function ajuda(): string
    {
        return match ($this) {
            self::Ciencia => 'Você viu a nota, mas ainda não confirmou nem recusou. Libera o arquivo completo para download.',
            self::Confirmacao => 'A compra é sua e a mercadoria foi recebida. É a resposta definitiva.',
            self::Desconhecimento => 'Você avisa a Receita que esta nota foi emitida contra o seu CNPJ sem a sua participação.',
            self::NaoRealizada => 'A nota é sua, mas o negócio não se concretizou (a mercadoria não foi entregue, por exemplo).',
        };
    }

    public function cor(): string
    {
        return match ($this) {
            self::Ciencia => 'blue',
            self::Confirmacao => 'success',
            self::Desconhecimento, self::NaoRealizada => 'danger',
        };
    }

    /**
     * Respostas que a Receita trata como definitivas e que nao podem ser desfeitas.
     */
    public function isDefinitiva(): bool
    {
        return $this !== self::Ciencia;
    }

    /**
     * Só o "desconhecimento" e a "operação não realizada" exigem justificativa da empresa.
     */
    public function exigeJustificativa(): bool
    {
        return $this === self::NaoRealizada;
    }
}
