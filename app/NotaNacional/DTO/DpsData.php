<?php

namespace App\NotaNacional\DTO;

readonly class DpsData
{
    /**
     * @param  array<string, mixed>  $prestador
     */
    public function __construct(
        public array $prestador,
        public TomadorData $tomador,
        public ServicoData $servico,
        public ValoresData $valores,
        /**
         * Nulo quando o serviço faturado ainda não tem os códigos da reforma: a nota sai
         * sem o grupo, o que o sistema nacional aceita até 31/12/2026.
         */
        public ?IbsCbsData $ibsCbs = null,
    ) {}
}
