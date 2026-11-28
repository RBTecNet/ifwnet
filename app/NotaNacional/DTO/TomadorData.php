<?php

namespace App\NotaNacional\DTO;

readonly class TomadorData
{
    public function __construct(
        public string $documento,
        public string $nome,
        public ?string $email,
        public ?string $telefone,
        public string $endereco,
        public ?string $logradouro = null,
        public ?string $numero = null,
        public ?string $complemento = null,
        public ?string $bairro = null,
        public ?string $codigoMunicipio = null,
        public ?string $cep = null,
    ) {}
}
