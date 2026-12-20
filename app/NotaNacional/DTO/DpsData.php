<?php

namespace App\NotaNacional\DTO;

readonly class DpsData
{
    /**
     * @param  array<string, mixed>  $prestador
     * @param  array<string, mixed>  $grupos
     */
    public function __construct(
        public array $prestador,
        public TomadorData $tomador,
        public ServicoData $servico,
        public ValoresData $valores,
        public ?IbsCbsData $ibsCbs = null,
        public ?TomadorData $destinatario = null,
        public array $grupos = [],
    ) {}
}
