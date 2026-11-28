<?php

namespace App\Enums\Fiscal;

/**
 * Origem da mercadoria, exigida em cada item da NF-e.
 *
 * Alem de ser obrigatoria, ela muda o imposto: produto importado paga aliquota
 * interestadual de 4% em vez de 7% ou 12%.
 */
enum OrigemMercadoria: int
{
    case Nacional = 0;
    case ImportacaoDireta = 1;
    case AdquiridaNoMercadoInterno = 2;
    case NacionalComImportacaoAcima40 = 3;
    case NacionalComProcessoProdutivoBasico = 4;
    case NacionalComImportacaoAte40 = 5;
    case ImportacaoDiretaSemSimilar = 6;
    case AdquiridaNoMercadoInternoSemSimilar = 7;
    case NacionalComImportacaoAcima70 = 8;

    public function label(): string
    {
        return match ($this) {
            self::Nacional => 'Nacional',
            self::ImportacaoDireta => 'Importada diretamente por mim',
            self::AdquiridaNoMercadoInterno => 'Importada, comprada aqui no Brasil',
            self::NacionalComImportacaoAcima40 => 'Nacional, com mais de 40% de peças importadas',
            self::NacionalComProcessoProdutivoBasico => 'Nacional, com incentivo fiscal do governo',
            self::NacionalComImportacaoAte40 => 'Nacional, com até 40% de peças importadas',
            self::ImportacaoDiretaSemSimilar => 'Importada diretamente, sem similar nacional',
            self::AdquiridaNoMercadoInternoSemSimilar => 'Importada e comprada aqui, sem similar nacional',
            self::NacionalComImportacaoAcima70 => 'Nacional, com mais de 70% de peças importadas',
        };
    }

    /**
     * Origens sujeitas a aliquota interestadual de 4% (Resolucao do Senado 13/2012).
     *
     * Atencao: nem toda mercadoria importada entra aqui. As origens 6 e 7 (importadas SEM
     * similar nacional, lista CAMEX) ficam de fora e mantem os 7% ou 12% normais — tratar
     * todas as importadas igual daria imposto errado na nota.
     */
    public function sujeitaAliquotaInterestadual4(): bool
    {
        return in_array($this, [
            self::ImportacaoDireta,
            self::AdquiridaNoMercadoInterno,
            self::NacionalComImportacaoAcima40,
            self::NacionalComImportacaoAcima70,
        ], true);
    }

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
