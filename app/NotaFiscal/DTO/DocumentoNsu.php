<?php

namespace App\NotaFiscal\DTO;

use App\Models\Cedente;
use App\Models\Nfe;
use App\Models\NfeRecebida;
use Carbon\CarbonInterface;

/**
 * Uma linha da tela de NF-e NSU.
 *
 * A tela mostra as duas direcoes lado a lado, e elas vem de lugares diferentes: o que a empresa
 * emitiu esta em `nfes` (nos montamos a nota), e o que emitiram contra ela chega pela Distribuicao
 * DFe da Receita, em `nfe_recebidas`. Este objeto e o denominador comum das duas — a tela nunca
 * precisa saber de qual tabela a linha veio.
 */
readonly class DocumentoNsu
{
    public const DIRECAO_EMITIDA = 'emitida';

    public const DIRECAO_RECEBIDA = 'recebida';

    public function __construct(
        public string $direcao,
        public int $id,
        public ?string $chave,
        public ?string $numero,
        public ?string $serie,
        public ?CarbonInterface $emitidaEm,
        public ?string $emitenteNome,
        public ?string $emitenteDocumento,
        public ?string $destinatarioNome,
        public ?string $destinatarioDocumento,
        public float $valorTotal,
        public string $situacao,
        public ?string $xmlPath,
        public bool $podeImprimir,
        public bool $podeManifestar = false,
        public ?string $manifestacao = null,
    ) {}

    public function temXml(): bool
    {
        return filled($this->xmlPath);
    }

    /**
     * Chave estavel para selecao em massa: a tela mistura duas tabelas, e os ids se repetem entre
     * elas. "recebida:12" e "emitida:12" sao documentos diferentes.
     */
    public function selecao(): string
    {
        return $this->direcao.':'.$this->id;
    }

    public static function daNotaEmitida(Nfe $nfe): self
    {
        return new self(
            direcao: self::DIRECAO_EMITIDA,
            id: $nfe->id,
            chave: $nfe->chave_acesso,
            numero: $nfe->numero !== null ? (string) $nfe->numero : null,
            serie: $nfe->serie !== null ? (string) $nfe->serie : null,
            emitidaEm: $nfe->autorizada_em ?? $nfe->created_at,
            emitenteNome: $nfe->cedente?->razao_social,
            emitenteDocumento: $nfe->cedente?->cnpj,
            destinatarioNome: $nfe->cliente?->razao_social,
            destinatarioDocumento: $nfe->cliente?->cnpj,
            valorTotal: (float) $nfe->valor_total,
            situacao: $nfe->status->label(),
            xmlPath: $nfe->xml_path,
            /** O DANFE nasce do XML autorizado: sem autorizacao nao existe papel legitimo. */
            podeImprimir: $nfe->status->existePeranteOFisco() && filled($nfe->xml_path),
        );
    }

    public static function daNotaRecebida(NfeRecebida $recebida, Cedente $cedente): self
    {
        return new self(
            direcao: self::DIRECAO_RECEBIDA,
            id: $recebida->id,
            chave: $recebida->chave_acesso,
            numero: self::numeroDaChave($recebida->chave_acesso),
            serie: self::serieDaChave($recebida->chave_acesso),
            emitidaEm: $recebida->emitida_em,
            emitenteNome: $recebida->nome_emitente,
            emitenteDocumento: $recebida->cnpj_emitente,
            destinatarioNome: $cedente->razao_social,
            destinatarioDocumento: $cedente->cnpj,
            valorTotal: (float) $recebida->valor_total,
            situacao: $recebida->temXmlCompleto() ? 'Completa' : 'Resumo',
            xmlPath: $recebida->xml_path,
            /**
             * A Receita so entrega o XML completo depois da manifestacao; do resumo nao se tira
             * DANFE, porque o resumo nao tem os itens da nota.
             */
            podeImprimir: $recebida->temXmlCompleto(),
            podeManifestar: $recebida->podeManifestar(),
            manifestacao: $recebida->manifestacao?->label(),
        );
    }

    /**
     * A nota recebida chega sem numero e sem serie proprios — mas os dois estao dentro da chave de
     * acesso, em posicoes fixas do layout da Receita.
     */
    private static function serieDaChave(?string $chave): ?string
    {
        if ($chave === null || mb_strlen($chave) !== 44) {
            return null;
        }

        return ltrim(mb_substr($chave, 22, 3), '0') ?: '0';
    }

    private static function numeroDaChave(?string $chave): ?string
    {
        if ($chave === null || mb_strlen($chave) !== 44) {
            return null;
        }

        return ltrim(mb_substr($chave, 25, 9), '0') ?: '0';
    }
}
