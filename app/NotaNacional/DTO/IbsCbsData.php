<?php

namespace App\NotaNacional\DTO;

/**
 * Grupo IBS/CBS da DPS, na forma em que o emitente declara.
 *
 * A DPS NÃO leva alíquota nem valor: quem calcula é a Calculadora de Tributos do sistema
 * nacional, que devolve os valores já apurados dentro da NFS-e gerada. O que declaramos é
 * a classificação da operação.
 */
readonly class IbsCbsData
{
    /**
     * @param  string  $classificacaoTributaria  cClassTrib — 6 dígitos da tabela oficial
     * @param  string  $situacaoTributaria  CST — 3 dígitos, derivado da classificação
     * @param  string  $indicadorOperacao  cIndOp — 6 dígitos, tipo e local da operação
     * @param  string  $finalidade  finNFSe — só existe o valor 0 (NFS-e regular)
     * @param  string  $indicadorDestinatario  indDest — 0 quando o tomador é o destinatário
     */
    public function __construct(
        public string $classificacaoTributaria,
        public string $situacaoTributaria,
        public string $indicadorOperacao,
        public string $finalidade = '0',
        public string $indicadorDestinatario = '0',
    ) {}
}
