<?php

namespace App\NotaFiscal\DTO;

use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * O que a SEFAZ respondeu, ja normalizado.
 *
 * O XML cru fica guardado porque a nota autorizada precisa ser arquivada por 5 anos exatamente
 * como veio.
 */
readonly class RespostaSefaz
{
    public function __construct(
        public string $codigo,
        public string $motivo,
        public ?string $protocolo = null,
        public ?string $chave = null,
        public ?string $recibo = null,
        /** XML protocolado (nfeProc), quando a nota foi autorizada. */
        public ?string $xmlProtocolado = null,
        /** Resposta bruta, para diagnostico. */
        public ?string $xmlBruto = null,
    ) {}

    public function autorizada(): bool
    {
        return RejeicoesSefaz::isAutorizada($this->codigo);
    }

    public function servicoIndisponivel(): bool
    {
        return RejeicoesSefaz::isServicoIndisponivel($this->codigo);
    }

    public function aguardandoProcessamento(): bool
    {
        return RejeicoesSefaz::isProcessamentoAssincrono($this->codigo);
    }

    public function duplicidade(): bool
    {
        return RejeicoesSefaz::isDuplicidade($this->codigo);
    }

    public function denegada(): bool
    {
        return RejeicoesSefaz::isDenegada($this->codigo);
    }

    public function motivoAmigavel(): string
    {
        return RejeicoesSefaz::traduzir($this->codigo, $this->motivo);
    }
}
