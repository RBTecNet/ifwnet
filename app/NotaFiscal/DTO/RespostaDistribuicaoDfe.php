<?php

namespace App\NotaFiscal\DTO;

use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * Resposta da consulta de notas emitidas contra o CNPJ da empresa.
 */
readonly class RespostaDistribuicaoDfe
{
    /**
     * @param  array<int, DocumentoDistribuido>  $documentos
     */
    public function __construct(
        public string $codigo,
        public string $motivo,
        public int $ultimoNsu,
        public int $maximoNsu,
        public array $documentos = [],
    ) {}

    /**
     * Nao ha nada novo. A SEFAZ pune consulta repetida: depois deste codigo, so voltar daqui a
     * uma hora.
     */
    public function nenhumDocumento(): bool
    {
        return trim($this->codigo) === RejeicoesSefaz::NENHUM_DOCUMENTO_LOCALIZADO;
    }

    public function temDocumentos(): bool
    {
        return $this->documentos !== [];
    }

    /**
     * Ainda ha paginas para buscar.
     */
    public function temMaisPaginas(): bool
    {
        return $this->ultimoNsu < $this->maximoNsu;
    }
}
