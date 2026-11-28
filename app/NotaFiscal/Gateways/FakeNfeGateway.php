<?php

namespace App\NotaFiscal\Gateways;

use App\Enums\Fiscal\ManifestacaoDestinatario;
use App\Models\Cedente;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\DocumentoDistribuido;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\NotaFiscal\DTO\RespostaSefaz;

/**
 * SEFAZ de mentira, usada nos testes.
 *
 * Cada cenario que a Receita pode devolver (autorizou, recusou, esta fora do ar, ja existe nota
 * igual) vira um metodo aqui, para que o comportamento do sistema em cada um deles seja provado
 * sem jamais tocar no ambiente real — uma nota emitida por engano contra a producao da SEFAZ e
 * um problema fiscal de verdade, nao um teste vermelho.
 */
class FakeNfeGateway implements NfeGatewayContract
{
    /** @var array<int, array{metodo: string, argumentos: array<string, mixed>}> */
    public array $chamadas = [];

    private ?RespostaSefaz $respostaTransmissao = null;

    private ?RespostaSefaz $respostaRecibo = null;

    private ?RespostaSefaz $respostaChave = null;

    private ?RespostaSefaz $respostaEvento = null;

    private ?RespostaSefaz $respostaInutilizacao = null;

    private ?RespostaSefaz $respostaManifestacao = null;

    /** @var array<int, RespostaDistribuicaoDfe> paginas devolvidas em sequencia */
    private array $paginasDistribuicao = [];

    public function assinar(Cedente $cedente, string $xml): string
    {
        $this->chamadas[] = ['metodo' => 'assinar', 'argumentos' => ['cedente_id' => $cedente->id]];

        /** O fake nao assina de verdade; devolve o XML marcado para o teste saber que passou por aqui. */
        return str_replace('</NFe>', '<Signature>assinatura-de-teste</Signature></NFe>', $xml);
    }

    public function transmitir(Cedente $cedente, string $xmlAssinado): RespostaSefaz
    {
        $this->chamadas[] = ['metodo' => 'transmitir', 'argumentos' => ['xml' => $xmlAssinado]];

        return $this->respostaTransmissao ?? $this->autorizacaoPadrao($xmlAssinado);
    }

    public function consultarRecibo(Cedente $cedente, string $recibo): RespostaSefaz
    {
        $this->chamadas[] = ['metodo' => 'consultarRecibo', 'argumentos' => ['recibo' => $recibo]];

        return $this->respostaRecibo ?? $this->autorizacaoPadrao();
    }

    public function consultarChave(Cedente $cedente, string $chave): RespostaSefaz
    {
        $this->chamadas[] = ['metodo' => 'consultarChave', 'argumentos' => ['chave' => $chave]];

        return $this->respostaChave ?? new RespostaSefaz(
            codigo: '100',
            motivo: 'Autorizado o uso da NF-e',
            protocolo: '135240000000001',
            chave: $chave,
            xmlProtocolado: '<nfeProc><NFe/></nfeProc>',
        );
    }

    public function cancelar(Cedente $cedente, string $chave, string $justificativa, string $protocolo): RespostaSefaz
    {
        $this->chamadas[] = [
            'metodo' => 'cancelar',
            'argumentos' => ['chave' => $chave, 'justificativa' => $justificativa, 'protocolo' => $protocolo],
        ];

        return $this->respostaEvento ?? new RespostaSefaz(
            codigo: '135',
            motivo: 'Evento registrado e vinculado a NF-e',
            protocolo: '135240000000009',
            chave: $chave,
        );
    }

    public function cartaCorrecao(Cedente $cedente, string $chave, string $correcao, int $sequencia): RespostaSefaz
    {
        $this->chamadas[] = [
            'metodo' => 'cartaCorrecao',
            'argumentos' => ['chave' => $chave, 'correcao' => $correcao, 'sequencia' => $sequencia],
        ];

        return $this->respostaEvento ?? new RespostaSefaz(
            codigo: '135',
            motivo: 'Evento registrado e vinculado a NF-e',
            protocolo: '135240000000010',
            chave: $chave,
        );
    }

    public function inutilizar(
        Cedente $cedente,
        int $serie,
        int $numeroInicial,
        int $numeroFinal,
        string $justificativa,
    ): RespostaSefaz {
        $this->chamadas[] = [
            'metodo' => 'inutilizar',
            'argumentos' => [
                'serie' => $serie,
                'numero_inicial' => $numeroInicial,
                'numero_final' => $numeroFinal,
                'justificativa' => $justificativa,
            ],
        ];

        return $this->respostaInutilizacao ?? new RespostaSefaz(
            codigo: '102',
            motivo: 'Inutilizacao de numero homologado',
            protocolo: '135240000000011',
        );
    }

    public function distribuirDfe(Cedente $cedente, int $ultimoNsu): RespostaDistribuicaoDfe
    {
        $this->chamadas[] = ['metodo' => 'distribuirDfe', 'argumentos' => ['ultimo_nsu' => $ultimoNsu]];

        if ($this->paginasDistribuicao !== []) {
            return array_shift($this->paginasDistribuicao);
        }

        return new RespostaDistribuicaoDfe(
            codigo: '137',
            motivo: 'Nenhum documento localizado',
            ultimoNsu: $ultimoNsu,
            maximoNsu: $ultimoNsu,
        );
    }

    public function manifestar(
        Cedente $cedente,
        string $chave,
        ManifestacaoDestinatario $manifestacao,
        string $justificativa = '',
    ): RespostaSefaz {
        $this->chamadas[] = [
            'metodo' => 'manifestar',
            'argumentos' => [
                'chave' => $chave,
                'manifestacao' => $manifestacao->value,
                'justificativa' => $justificativa,
            ],
        ];

        return $this->respostaManifestacao ?? new RespostaSefaz(
            codigo: '135',
            motivo: 'Evento registrado e vinculado a NF-e',
            protocolo: '135240000000012',
            chave: $chave,
        );
    }

    /* ----------------------------------------------------------------------
     | Cenarios que o teste escolhe
     |---------------------------------------------------------------------- */

    public function responderManifestacaoCom(RespostaSefaz $resposta): self
    {
        $this->respostaManifestacao = $resposta;

        return $this;
    }

    public function autorizarProximaNota(string $chave = '51260712345678000199550010000000011000000017'): self
    {
        $this->respostaTransmissao = new RespostaSefaz(
            codigo: '100',
            motivo: 'Autorizado o uso da NF-e',
            protocolo: '135240000000001',
            chave: $chave,
            xmlProtocolado: '<nfeProc versao="4.00"><NFe/><protNFe/></nfeProc>',
        );

        return $this;
    }

    public function rejeitarProximaNota(string $codigo = '562', string $motivo = 'Rejeicao: NCM invalido'): self
    {
        $this->respostaTransmissao = new RespostaSefaz(codigo: $codigo, motivo: $motivo);

        return $this;
    }

    /**
     * A SEFAZ esta fora do ar: a nota esta certa, so nao da para enviar agora.
     */
    public function sefazForaDoAr(): self
    {
        $this->respostaTransmissao = new RespostaSefaz(
            codigo: '108',
            motivo: 'Servico Paralisado Momentaneamente',
        );

        return $this;
    }

    /**
     * A SEFAZ recebeu mas vai responder depois.
     */
    public function aceitarLoteERespondeDepois(string $recibo = '351000000000001'): self
    {
        $this->respostaTransmissao = new RespostaSefaz(
            codigo: '103',
            motivo: 'Lote recebido com sucesso',
            recibo: $recibo,
        );

        return $this;
    }

    /**
     * Ja existe nota igual na SEFAZ.
     */
    public function acusarDuplicidade(): self
    {
        $this->respostaTransmissao = new RespostaSefaz(
            codigo: '204',
            motivo: 'Rejeicao: Duplicidade de NF-e',
        );

        return $this;
    }

    public function responderReciboCom(RespostaSefaz $resposta): self
    {
        $this->respostaRecibo = $resposta;

        return $this;
    }

    public function responderChaveCom(RespostaSefaz $resposta): self
    {
        $this->respostaChave = $resposta;

        return $this;
    }

    public function responderEventoCom(RespostaSefaz $resposta): self
    {
        $this->respostaEvento = $resposta;

        return $this;
    }

    public function responderInutilizacaoCom(RespostaSefaz $resposta): self
    {
        $this->respostaInutilizacao = $resposta;

        return $this;
    }

    /**
     * @param  array<int, RespostaDistribuicaoDfe>  $paginas
     */
    public function responderDistribuicaoCom(array $paginas): self
    {
        $this->paginasDistribuicao = $paginas;

        return $this;
    }

    public function chamou(string $metodo): bool
    {
        return collect($this->chamadas)->contains(fn (array $chamada) => $chamada['metodo'] === $metodo);
    }

    public function vezesQueChamou(string $metodo): int
    {
        return collect($this->chamadas)->where('metodo', $metodo)->count();
    }

    /**
     * @return array<int, DocumentoDistribuido>
     */
    public function documentosEnviados(): array
    {
        return [];
    }

    private function autorizacaoPadrao(?string $xml = null): RespostaSefaz
    {
        return new RespostaSefaz(
            codigo: '100',
            motivo: 'Autorizado o uso da NF-e',
            protocolo: '135240000000001',
            chave: $this->chaveDoXml($xml) ?? '51260712345678000199550010000000011000000017',
            xmlProtocolado: '<nfeProc versao="4.00"><NFe/><protNFe/></nfeProc>',
        );
    }

    /**
     * Extrai a chave do XML enviado, para o fake devolver a MESMA chave que a nota carrega —
     * assim o teste pega de verdade um descasamento entre o que foi montado e o que foi gravado.
     */
    private function chaveDoXml(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        if (preg_match('/Id="NFe(\d{44})"/', $xml, $encontrado) === 1) {
            return $encontrado[1];
        }

        return null;
    }
}
