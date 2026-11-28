<?php

namespace App\NotaNacional\DTO;

readonly class ServicoData
{
    public function __construct(
        public string $descricao,
        public string $codigoTributacaoNacional,
        public string $codigoTributacaoMunicipal,
        public string $codigoNbs,
        public string $codigoMunicipioPrestacao,
    ) {}
}
