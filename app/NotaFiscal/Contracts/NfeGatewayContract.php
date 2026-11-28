<?php

namespace App\NotaFiscal\Contracts;

use App\Enums\Fiscal\ManifestacaoDestinatario;
use App\Models\Cedente;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\NotaFiscal\DTO\RespostaSefaz;

/**
 * Tudo que o modulo precisa da SEFAZ.
 *
 * Existe como contrato para que os testes NUNCA falem com a Receita de verdade: em teste, o
 * container recebe o FakeNfeGateway. Uma nota emitida por engano contra o ambiente de producao
 * da SEFAZ e um problema fiscal real, nao um teste vermelho.
 */
interface NfeGatewayContract
{
    /**
     * Assina o XML da nota com o certificado digital da empresa.
     */
    public function assinar(Cedente $cedente, string $xml): string;

    /**
     * Envia a nota assinada. Sincrono: a SEFAZ costuma responder na hora.
     */
    public function transmitir(Cedente $cedente, string $xmlAssinado): RespostaSefaz;

    /**
     * Busca o resultado de um lote que a SEFAZ recebeu mas ainda nao respondeu.
     */
    public function consultarRecibo(Cedente $cedente, string $recibo): RespostaSefaz;

    /**
     * Consulta uma nota pela chave. Usado para reconciliar duplicidade.
     */
    public function consultarChave(Cedente $cedente, string $chave): RespostaSefaz;

    public function cancelar(Cedente $cedente, string $chave, string $justificativa, string $protocolo): RespostaSefaz;

    public function cartaCorrecao(Cedente $cedente, string $chave, string $correcao, int $sequencia): RespostaSefaz;

    public function inutilizar(
        Cedente $cedente,
        int $serie,
        int $numeroInicial,
        int $numeroFinal,
        string $justificativa,
    ): RespostaSefaz;

    /**
     * Notas emitidas CONTRA o CNPJ da empresa (compras). Cursor por NSU.
     */
    public function distribuirDfe(Cedente $cedente, int $ultimoNsu): RespostaDistribuicaoDfe;

    /**
     * Responde à Receita sobre uma nota emitida contra a empresa.
     *
     * É por aqui que se avisa que uma nota foi emitida indevidamente contra o CNPJ.
     */
    public function manifestar(
        Cedente $cedente,
        string $chave,
        ManifestacaoDestinatario $manifestacao,
        string $justificativa = '',
    ): RespostaSefaz;
}
