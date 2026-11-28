<?php

namespace App\Enums\Fiscal;

/**
 * Regime tributario do emitente — o "CRT" da NF-e.
 *
 * E a informacao que mais muda a nota: quem e do Simples Nacional nao destaca ICMS
 * (usa os codigos CSOSN), quem e do Regime Normal destaca (usa os codigos CST).
 */
enum RegimeTributario: int
{
    case SimplesNacional = 1;
    case SimplesExcessoSublimite = 2;
    case RegimeNormal = 3;
    case Mei = 4;

    /**
     * Rotulo para o usuario, sem sigla.
     */
    public function label(): string
    {
        return match ($this) {
            self::SimplesNacional => 'Simples Nacional',
            self::SimplesExcessoSublimite => 'Simples Nacional (faturamento acima do sublimite)',
            self::RegimeNormal => 'Lucro Presumido ou Lucro Real',
            self::Mei => 'MEI — Microempreendedor Individual',
        };
    }

    /**
     * Explicacao de uma linha, mostrada abaixo do campo no cadastro.
     */
    public function ajuda(): string
    {
        return match ($this) {
            self::SimplesNacional => 'O imposto sai na guia unica do Simples; a nota nao destaca ICMS.',
            self::SimplesExcessoSublimite => 'Empresa do Simples que passou do limite estadual e recolhe o ICMS por fora.',
            self::RegimeNormal => 'A nota destaca o ICMS separadamente, com aliquota por estado.',
            self::Mei => 'O imposto sai na guia mensal fixa; a nota nao destaca ICMS.',
        };
    }

    /**
     * Regimes que NAO destacam ICMS na nota (usam os codigos CSOSN em vez de CST).
     */
    public function isSimples(): bool
    {
        return $this !== self::RegimeNormal;
    }

    /**
     * O Regime Normal e o unico que calcula e destaca o imposto item a item.
     */
    public function destacaIcms(): bool
    {
        return $this === self::RegimeNormal;
    }

    /**
     * Le o valor gravado no cedente sem explodir com lixo do cadastro legado.
     */
    public static function tentarDe(mixed $valor): ?self
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return self::tryFrom((int) $valor);
    }

    /**
     * @return array<int, string>
     */
    public static function paraSelect(): array
    {
        $opcoes = [];

        foreach (self::cases() as $caso) {
            $opcoes[$caso->value] = $caso->label();
        }

        return $opcoes;
    }
}
