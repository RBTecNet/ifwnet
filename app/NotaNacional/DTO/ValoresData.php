<?php

namespace App\NotaNacional\DTO;

readonly class ValoresData
{
    public function __construct(
        public float $valorServico,
        public ?float $valorIss,
        public ?float $valorPis,
        public ?float $valorCofins,
        public ?float $valorCsll,
        public ?float $valorLiquido,
        public bool $issRetido,
    ) {}
}
