<?php

namespace App\Enums\Fiscal;

/**
 * Situacao da nota de venda.
 *
 * Rejeitada NAO e um beco sem saida: a SEFAZ recusou, o numero continua reservado e a nota volta
 * a ser editavel para o usuario corrigir e reenviar. Autorizada, sim, e definitiva — dali so sai
 * por cancelamento.
 */
enum NfeStatus: string
{
    case Rascunho = 'rascunho';
    case Convertida = 'convertida';
    case Transmitindo = 'transmitindo';
    case AguardandoRetorno = 'aguardando_retorno';
    case Autorizada = 'autorizada';
    case Rejeitada = 'rejeitada';
    case Denegada = 'denegada';
    case Cancelada = 'cancelada';

    public function label(): string
    {
        return match ($this) {
            self::Rascunho => 'Rascunho',
            self::Convertida => 'Convertida em NF-e',
            self::Transmitindo => 'Enviando',
            self::AguardandoRetorno => 'Aguardando a Receita',
            self::Autorizada => 'Autorizada',
            self::Rejeitada => 'Recusada',
            self::Denegada => 'Negada',
            self::Cancelada => 'Cancelada',
        };
    }

    /**
     * O que o usuario precisa entender sobre este estado.
     */
    public function ajuda(): string
    {
        return match ($this) {
            self::Rascunho => 'Ainda não foi enviada. Você pode alterar tudo.',
            self::Convertida => 'A venda foi transferida para um rascunho de NF-e.',
            self::Transmitindo => 'Estamos enviando a nota para a Receita.',
            self::AguardandoRetorno => 'A Receita recebeu e ainda está processando. Consultamos sozinhos em instantes.',
            self::Autorizada => 'A nota valeu. Já pode enviar o PDF e o arquivo ao cliente.',
            self::Rejeitada => 'A Receita recusou. Corrija o que ela apontou e envie de novo — o número da nota continua reservado.',
            self::Denegada => 'A Receita negou a nota por problema no cadastro do cliente ou da empresa. Ela não pode ser reenviada.',
            self::Cancelada => 'A nota foi cancelada junto à Receita.',
        };
    }

    /**
     * Cor semantica do componente <x-badge>.
     */
    public function cor(): string
    {
        return match ($this) {
            self::Rascunho, self::Convertida => 'neutral',
            self::Transmitindo, self::AguardandoRetorno => 'blue',
            self::Autorizada => 'success',
            self::Rejeitada => 'warning',
            self::Denegada, self::Cancelada => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Rascunho => 'pencil-square',
            self::Convertida => 'document-duplicate',
            self::Transmitindo => 'paper-airplane',
            self::AguardandoRetorno => 'clock',
            self::Autorizada => 'check-badge',
            self::Rejeitada => 'exclamation-triangle',
            self::Denegada => 'no-symbol',
            self::Cancelada => 'x-circle',
        };
    }

    /**
     * @return array<int, self>
     */
    public function transicoesPermitidas(): array
    {
        return match ($this) {
            self::Rascunho => [self::Transmitindo, self::Convertida],
            self::Transmitindo => [self::Autorizada, self::Rejeitada, self::Denegada, self::AguardandoRetorno, self::Rascunho],
            self::AguardandoRetorno => [self::Autorizada, self::Rejeitada, self::Denegada],
            // Recusada volta a ser editavel e pode ser reenviada com o mesmo numero.
            self::Rejeitada => [self::Transmitindo],
            self::Autorizada => [self::Cancelada],
            self::Denegada, self::Cancelada, self::Convertida => [],
        };
    }

    public function podeTransicionarPara(self $novo): bool
    {
        return in_array($novo, $this->transicoesPermitidas(), true);
    }

    public function isEditavel(): bool
    {
        return in_array($this, [self::Rascunho, self::Rejeitada], true);
    }

    public function isFinal(): bool
    {
        return $this->transicoesPermitidas() === [];
    }

    /**
     * Nota que ja existe perante a Receita e nao pode mais ser apagada do sistema.
     */
    public function existePeranteOFisco(): bool
    {
        return in_array($this, [self::Autorizada, self::Cancelada, self::Denegada], true);
    }
}
