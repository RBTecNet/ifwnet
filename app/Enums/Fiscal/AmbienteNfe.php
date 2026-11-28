<?php

namespace App\Enums\Fiscal;

/**
 * Ambiente da SEFAZ para a nota de venda.
 *
 * Homologacao e o ambiente de testes: a nota e autorizada de verdade, mas NAO tem valor fiscal.
 * Producao vale de verdade — nota emitida ali gera imposto e so sai com cancelamento.
 */
enum AmbienteNfe: string
{
    case Homologacao = 'homologacao';
    case Producao = 'producao';

    public function label(): string
    {
        return match ($this) {
            self::Homologacao => 'Testes',
            self::Producao => 'Valendo',
        };
    }

    public function descricao(): string
    {
        return match ($this) {
            self::Homologacao => 'As notas emitidas aqui não têm valor fiscal. Use para treinar e conferir.',
            self::Producao => 'As notas emitidas aqui valem de verdade e geram imposto.',
        };
    }

    public function cor(): string
    {
        return match ($this) {
            self::Homologacao => 'warning',
            self::Producao => 'success',
        };
    }

    /**
     * Codigo que a SEFAZ espera no campo tpAmb da nota.
     */
    public function codigoSefaz(): int
    {
        return match ($this) {
            self::Producao => 1,
            self::Homologacao => 2,
        };
    }
}
