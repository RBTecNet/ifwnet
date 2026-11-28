<?php

namespace App\Enums;

enum UnidadeMedida: string
{
    case Un = 'UN';
    case Kg = 'KG';
    case G = 'G';
    case L = 'L';
    case Ml = 'ML';
    case Cx = 'CX';
    case Pct = 'PCT';
    case M = 'M';
    case M2 = 'M2';
    case M3 = 'M3';
    case Par = 'PAR';
    case PÇ = 'PÇ';
    case PC = 'PC';

    public function label(): string
    {
        return match ($this) {
            self::Un => 'Unidade',
            self::Kg => 'Quilograma',
            self::G => 'Grama',
            self::L => 'Litro',
            self::Ml => 'Mililitro',
            self::Cx => 'Caixa',
            self::Pct => 'Pacote',
            self::M => 'Metro',
            self::M2 => 'Metro quadrado',
            self::M3 => 'Metro cúbico',
            self::Par => 'Par',
            self::PÇ => 'Peça',
            self::PC => 'Peça',
        };
    }
}
