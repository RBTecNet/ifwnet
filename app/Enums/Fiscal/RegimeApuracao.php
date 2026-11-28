<?php

namespace App\Enums\Fiscal;

/**
 * Regime de apuração dos tributos federais da EMPRESA, usado no cálculo dos tributos do
 * serviço gravados na parcela.
 *
 * NÃO é o CRT da nota de venda (RegimeTributario): o CRT junta Lucro Presumido e Lucro Real
 * em "Regime Normal", e aqui os dois precisam estar separados porque o PIS/COFINS muda entre
 * eles (cumulativo × não cumulativo). Também não é `cedentes.regime_tributario`, campo legado
 * de significado conflitante.
 */
enum RegimeApuracao: string
{
    case Mei = 'mei';
    case SimplesNacional = 'simples_nacional';
    case LucroPresumido = 'lucro_presumido';
    case LucroReal = 'lucro_real';

    public function label(): string
    {
        return match ($this) {
            self::Mei => 'MEI — Microempreendedor Individual',
            self::SimplesNacional => 'Simples Nacional (ME/EPP)',
            self::LucroPresumido => 'Lucro Presumido',
            self::LucroReal => 'Lucro Real',
        };
    }

    /**
     * MEI é optante do Simples Nacional (LC 123/2006, art. 18-A): as exclusões de retenção
     * que a lei dá ao "optante pelo Simples" valem para os dois.
     */
    public function optanteSimples(): bool
    {
        return $this === self::Mei || $this === self::SimplesNacional;
    }

    /**
     * Alíquotas de PIS/COFINS da apuração própria previstas em lei para o regime.
     * Presumido: cumulativo (Lei 9.715/1998, art. 8º; LC 70/1991 c/c Lei 9.718/1998, art. 8º).
     * Real: não cumulativo (Lei 10.637/2002, art. 2º; Lei 10.833/2003, art. 2º).
     * Optantes do Simples recolhem no DAS e não têm apuração própria.
     *
     * @return array{pis: float, cofins: float}|null
     */
    public function aliquotasPisCofinsPadrao(): ?array
    {
        return match ($this) {
            self::LucroPresumido => ['pis' => 0.65, 'cofins' => 3.00],
            self::LucroReal => ['pis' => 1.65, 'cofins' => 7.60],
            default => null,
        };
    }

    /**
     * @return array<string, string>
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
