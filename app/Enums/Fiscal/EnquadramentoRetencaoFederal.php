<?php

namespace App\Enums\Fiscal;

/**
 * Em qual hipótese legal de retenção federal o serviço se enquadra.
 *
 * É um fato do serviço que o sistema não deduz do código de tributação: a lei descreve os
 * serviços por natureza, e a mesma atividade pode ou não se enquadrar conforme o contrato.
 * Quem classifica é a empresa (normalmente com o contador).
 *
 *   - Lei 10.833/2003, art. 30: retenção de PIS 0,65%, COFINS 3% e CSLL 1% (art. 31);
 *   - RIR/2018 (Decreto 9.580), art. 714: IRRF 1,5% sobre serviços profissionais;
 *   - RIR/2018, art. 716: IRRF 1% sobre limpeza, conservação, segurança, vigilância e
 *     locação de mão de obra.
 */
enum EnquadramentoRetencaoFederal: string
{
    case Nenhum = 'nenhum';
    case ServicoProfissional = 'servico_profissional';
    case LimpezaSegurancaLocacao = 'limpeza_seguranca_locacao';
    case DemaisArt30 = 'demais_art30';

    public function label(): string
    {
        return match ($this) {
            self::Nenhum => 'Sem retenção federal',
            self::ServicoProfissional => 'Serviço profissional (RIR, art. 714)',
            self::LimpezaSegurancaLocacao => 'Limpeza, conservação, segurança, vigilância ou locação de mão de obra (RIR, art. 716)',
            self::DemaisArt30 => 'Manutenção, transporte de valores, assessoria creditícia/mercadológica, gestão de crédito, seleção de riscos ou administração de contas (Lei 10.833, art. 30)',
        };
    }

    /**
     * Todos, menos "nenhum", estão na lista do art. 30 da Lei 10.833/2003 — inclusive os
     * serviços profissionais e os de limpeza/segurança/locação.
     */
    public function retemPisCofinsCsll(): bool
    {
        return $this !== self::Nenhum;
    }

    /**
     * Alíquota do IRRF (%), ou null quando o serviço não está nos arts. 714/716 do RIR.
     * Os serviços que só constam do art. 30 da Lei 10.833 (manutenção, transporte de
     * valores…) não têm IRRF na fonte por essa hipótese.
     */
    public function aliquotaIrrf(): ?float
    {
        return match ($this) {
            self::ServicoProfissional => 1.50,
            self::LimpezaSegurancaLocacao => 1.00,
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
