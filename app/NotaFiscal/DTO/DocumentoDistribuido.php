<?php

namespace App\NotaFiscal\DTO;

/**
 * Um documento devolvido pela consulta de notas recebidas.
 *
 * Pode vir como resumo (so os dados principais) ou completo (o XML inteiro). O XML completo so
 * e liberado depois que a empresa se manifesta dizendo que esta ciente da operacao.
 */
readonly class DocumentoDistribuido
{
    public function __construct(
        public int $nsu,
        /** resumo | completo | evento */
        public string $tipo,
        public ?string $chave,
        public ?string $cnpjEmitente,
        public ?string $nomeEmitente,
        public ?float $valorTotal,
        public ?string $dataEmissao,
        public ?string $situacao,
        public string $xml,
    ) {}
}
