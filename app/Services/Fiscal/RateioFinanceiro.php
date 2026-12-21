<?php

namespace App\Services\Fiscal;

use Illuminate\Validation\ValidationException;

final class RateioFinanceiro
{
    public static function centavos(string|int|float $valor): int
    {
        $texto = is_float($valor) ? number_format($valor, 2, '.', '') : (string) $valor;

        return (int) bcmul($texto, '100', 0);
    }

    public static function reais(int|string $centavos): string
    {
        return bcdiv((string) $centavos, '100', 2);
    }

    /**
     * Maiores restos em centavos. Em empate prevalece a ordem de entrada.
     *
     * @param  array<int, int>  $pesos
     * @return array<int, int>
     */
    public static function distribuir(int $valor, array $pesos): array
    {
        if ($valor === 0) {
            return array_fill_keys(array_keys($pesos), 0);
        }
        $total = array_sum($pesos);
        if ($total <= 0 || min($pesos) < 0 || $valor < 0) {
            throw ValidationException::withMessages(['rateio' => 'Confira os valores e o saldo elegível para rateio.']);
        }

        $partes = $restos = [];
        $faltam = $valor;
        foreach ($pesos as $ordem => $peso) {
            $produto = bcmul((string) $valor, (string) $peso, 0);
            $partes[$ordem] = (int) bcdiv($produto, (string) $total, 0);
            $faltam -= $partes[$ordem];
            $restos[$ordem] = (int) bcmod($produto, (string) $total, 0);
        }
        arsort($restos, SORT_NUMERIC);
        foreach (array_slice(array_keys($restos), 0, $faltam) as $ordem) {
            $partes[$ordem]++;
        }

        return $partes;
    }
}
