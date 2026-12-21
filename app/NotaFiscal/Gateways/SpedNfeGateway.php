<?php

namespace App\NotaFiscal\Gateways;

use App\Enums\Fiscal\ManifestacaoDestinatario;
use App\Models\Cedente;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\DocumentoDistribuido;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Services\DependenciasNfe;
use Illuminate\Support\Facades\Storage;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapCurl;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;

/**
 * Conversa de verdade com a SEFAZ, usando a biblioteca sped-nfe.
 *
 * Toda a feiura do protocolo (XML de retorno, cStat, protocolo, nfeProc) morre aqui: quem chama
 * so ve um RespostaSefaz limpo.
 */
class SpedNfeGateway implements NfeGatewayContract
{
    /** @var array<int, Tools> uma nota costuma usar o mesmo Tools varias vezes na mesma requisicao */
    private array $ferramentas = [];

    public function assinar(Cedente $cedente, string $xml): string
    {
        return $this->tools($cedente)->signNFe($xml);
    }

    public function transmitir(Cedente $cedente, string $xmlAssinado): RespostaSefaz
    {
        $tools = $this->tools($cedente);

        /**
         * indSinc = 1: a SEFAZ processa e responde na mesma chamada. Ainda assim ela pode devolver
         * "recebi, respondo depois" (cStat 103/105) quando esta congestionada — por isso o codigo
         * que chama precisa saber lidar com o retorno assincrono.
         */
        $retorno = $tools->sefazEnviaLote([$xmlAssinado], (string) random_int(1, 999999999), 1);

        $resposta = $this->padronizar($retorno);

        $codigo = (string) ($resposta['protNFe']['infProt']['cStat'] ?? $resposta['cStat'] ?? '');
        $motivo = (string) ($resposta['protNFe']['infProt']['xMotivo'] ?? $resposta['xMotivo'] ?? '');
        $protocolo = $resposta['protNFe']['infProt']['nProt'] ?? null;
        $chave = $resposta['protNFe']['infProt']['chNFe'] ?? null;
        $recibo = $resposta['infRec']['nRec'] ?? null;

        $xmlProtocolado = null;

        if ($codigo === '100') {
            $xmlProtocolado = Complements::toAuthorize($xmlAssinado, $retorno);
        }

        return new RespostaSefaz(
            codigo: $codigo,
            motivo: $motivo,
            protocolo: $protocolo !== null ? (string) $protocolo : null,
            chave: $chave !== null ? (string) $chave : null,
            recibo: $recibo !== null ? (string) $recibo : null,
            xmlProtocolado: $xmlProtocolado,
            xmlBruto: $retorno,
        );
    }

    public function consultarRecibo(Cedente $cedente, string $recibo): RespostaSefaz
    {
        $retorno = $this->tools($cedente)->sefazConsultaRecibo($recibo);
        $resposta = $this->padronizar($retorno);

        return new RespostaSefaz(
            codigo: (string) ($resposta['protNFe']['infProt']['cStat'] ?? $resposta['cStat'] ?? ''),
            motivo: (string) ($resposta['protNFe']['infProt']['xMotivo'] ?? $resposta['xMotivo'] ?? ''),
            protocolo: isset($resposta['protNFe']['infProt']['nProt']) ? (string) $resposta['protNFe']['infProt']['nProt'] : null,
            chave: isset($resposta['protNFe']['infProt']['chNFe']) ? (string) $resposta['protNFe']['infProt']['chNFe'] : null,
            recibo: $recibo,
            xmlBruto: $retorno,
        );
    }

    public function consultarChave(Cedente $cedente, string $chave): RespostaSefaz
    {
        $retorno = $this->tools($cedente)->sefazConsultaChave($chave);
        $resposta = $this->padronizar($retorno);

        return new RespostaSefaz(
            codigo: (string) ($resposta['cStat'] ?? ''),
            motivo: (string) ($resposta['xMotivo'] ?? ''),
            protocolo: isset($resposta['protNFe']['infProt']['nProt']) ? (string) $resposta['protNFe']['infProt']['nProt'] : null,
            chave: $chave,
            xmlBruto: $retorno,
        );
    }

    public function cancelar(Cedente $cedente, string $chave, string $justificativa, string $protocolo): RespostaSefaz
    {
        $retorno = $this->tools($cedente)->sefazCancela($chave, $justificativa, $protocolo);

        return $this->respostaDeEvento($retorno, $chave);
    }

    public function cartaCorrecao(Cedente $cedente, string $chave, string $correcao, int $sequencia): RespostaSefaz
    {
        $retorno = $this->tools($cedente)->sefazCCe($chave, $correcao, $sequencia);

        return $this->respostaDeEvento($retorno, $chave);
    }

    public function inutilizar(
        Cedente $cedente,
        int $serie,
        int $numeroInicial,
        int $numeroFinal,
        string $justificativa,
    ): RespostaSefaz {
        $retorno = $this->tools($cedente)->sefazInutiliza($serie, $numeroInicial, $numeroFinal, $justificativa);
        $resposta = $this->padronizar($retorno);

        return new RespostaSefaz(
            codigo: (string) ($resposta['infInut']['cStat'] ?? $resposta['cStat'] ?? ''),
            motivo: (string) ($resposta['infInut']['xMotivo'] ?? $resposta['xMotivo'] ?? ''),
            protocolo: isset($resposta['infInut']['nProt']) ? (string) $resposta['infInut']['nProt'] : null,
            xmlBruto: $retorno,
        );
    }

    public function distribuirDfe(Cedente $cedente, int $ultimoNsu): RespostaDistribuicaoDfe
    {
        $retorno = $this->tools($cedente)->sefazDistDFe($ultimoNsu);
        $resposta = $this->padronizar($retorno);

        $documentos = [];

        foreach ($this->documentosDoRetorno($resposta) as $documento) {
            $documentos[] = $documento;
        }

        return new RespostaDistribuicaoDfe(
            codigo: (string) ($resposta['cStat'] ?? ''),
            motivo: (string) ($resposta['xMotivo'] ?? ''),
            ultimoNsu: (int) ($resposta['ultNSU'] ?? $ultimoNsu),
            maximoNsu: (int) ($resposta['maxNSU'] ?? $ultimoNsu),
            documentos: $documentos,
        );
    }

    public function manifestar(
        Cedente $cedente,
        string $chave,
        ManifestacaoDestinatario $manifestacao,
        string $justificativa = '',
    ): RespostaSefaz {
        $retorno = $this->tools($cedente)->sefazManifesta(
            $chave,
            (int) $manifestacao->value,
            $justificativa,
        );

        return $this->respostaDeEvento($retorno, $chave);
    }

    /**
     * @param  array<string, mixed>  $resposta
     * @return array<int, DocumentoDistribuido>
     */
    private function documentosDoRetorno(array $resposta): array
    {
        $lote = $resposta['loteDistDFeInt']['docZip'] ?? [];

        if ($lote === []) {
            return [];
        }

        /** Um unico documento vem como mapa; varios vem como lista. */
        if (isset($lote['@attributes'])) {
            $lote = [$lote];
        }

        $documentos = [];

        foreach ($lote as $item) {
            $nsu = (int) ($item['@attributes']['NSU'] ?? 0);
            $schema = (string) ($item['@attributes']['schema'] ?? '');
            $conteudo = (string) ($item['#'] ?? $item['value'] ?? '');

            if ($conteudo === '') {
                continue;
            }

            $xml = gzdecode(base64_decode($conteudo, true) ?: '');

            if ($xml === false) {
                continue;
            }

            $documentos[] = $this->documentoDoXml($nsu, $schema, $xml);
        }

        return $documentos;
    }

    private function documentoDoXml(int $nsu, string $schema, string $xml): DocumentoDistribuido
    {
        $dados = (new Standardize($xml))->toArray();

        $tipo = match (true) {
            str_starts_with($schema, 'resNFe') => 'resumo',
            str_starts_with($schema, 'procNFe') => 'completo',
            default => 'evento',
        };

        $resumo = $dados['resNFe'] ?? $dados;
        $nota = $dados['NFe']['infNFe'] ?? [];

        return new DocumentoDistribuido(
            nsu: $nsu,
            tipo: $tipo,
            chave: $this->primeiroValor([
                $resumo['chNFe'] ?? null,
                $dados['protNFe']['infProt']['chNFe'] ?? null,
                isset($nota['@attributes']['Id']) ? substr((string) $nota['@attributes']['Id'], 3) : null,
            ]),
            cnpjEmitente: $this->primeiroValor([
                $resumo['CNPJ'] ?? null,
                $nota['emit']['CNPJ'] ?? null,
            ]),
            nomeEmitente: $this->primeiroValor([
                $resumo['xNome'] ?? null,
                $nota['emit']['xNome'] ?? null,
            ]),
            valorTotal: isset($resumo['vNF']) ? (float) $resumo['vNF'] : (isset($nota['total']['ICMSTot']['vNF']) ? (float) $nota['total']['ICMSTot']['vNF'] : null),
            dataEmissao: $this->primeiroValor([
                $resumo['dhEmi'] ?? null,
                $nota['ide']['dhEmi'] ?? null,
            ]),
            situacao: $this->primeiroValor([$resumo['cSitNFe'] ?? null]),
            xml: $xml,
        );
    }

    /**
     * @param  array<int, mixed>  $valores
     */
    private function primeiroValor(array $valores): ?string
    {
        foreach ($valores as $valor) {
            if ($valor !== null && $valor !== '') {
                return (string) $valor;
            }
        }

        return null;
    }

    private function respostaDeEvento(string $retorno, string $chave): RespostaSefaz
    {
        $resposta = $this->padronizar($retorno);

        $evento = $resposta['retEvento']['infEvento'] ?? $resposta['infEvento'] ?? [];

        return new RespostaSefaz(
            codigo: (string) ($evento['cStat'] ?? $resposta['cStat'] ?? ''),
            motivo: (string) ($evento['xMotivo'] ?? $resposta['xMotivo'] ?? ''),
            protocolo: isset($evento['nProt']) ? (string) $evento['nProt'] : null,
            chave: $chave,
            xmlBruto: $retorno,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function padronizar(string $xml): array
    {
        return (new Standardize($xml))->toArray();
    }

    /**
     * Monta o Tools da empresa: certificado digital + ambiente + estado.
     */
    private function tools(Cedente $cedente): Tools
    {
        app(DependenciasNfe::class)->garantir();

        $fiscal = $cedente->fiscal;
        $configuracao = $cedente->configuracaoNfe;

        if ($fiscal === null || $configuracao === null) {
            throw new NfeGatewayException('A empresa não está configurada para emitir nota de venda.');
        }

        try {
            $fiscal->validarCertificadoOuFalhar();
        } catch (\InvalidArgumentException $erro) {
            throw new NfeGatewayException($erro->getMessage().' Confira o certificado e a senha em Configurações → Integrações → Certificado digital.', previous: $erro);
        }

        $caminho = $fiscal->certificado_path;

        if (blank($caminho) || ! Storage::disk('local')->exists($caminho)) {
            throw new NfeGatewayException('O certificado digital da empresa não foi encontrado.');
        }

        $certificado = Certificate::readPfx(
            Storage::disk('local')->get($caminho),
            (string) $fiscal->certificado_senha,
        );

        $configuracaoJson = json_encode([
            'atualizacao' => now()->format('Y-m-d H:i:s'),
            'tpAmb' => $configuracao->ambiente_nfe->codigoSefaz(),
            'razaosocial' => (string) $cedente->razao_social,
            'cnpj' => preg_replace('/\D/', '', (string) $cedente->cnpj),
            'ie' => preg_replace('/\D/', '', (string) $cedente->ie),
            'siglaUF' => strtoupper(trim((string) $cedente->uf)),
            'schemes' => ($cedente->modeloNfe === 65 || $cedente->debitoEncargo) ? 'PL_010g' : 'PL_009_V4',
            'versao' => '4.00',
            'tokenIBPT' => '',
            'CSC' => '',
            'CSCid' => '',
        ], JSON_THROW_ON_ERROR);

        $tools = new Tools($configuracaoJson, $certificado);
        $tools->model($cedente->modeloNfe);
        if ($cedente->modeloNfe === 65) {
            $tools->forceQRCodeVersion('300');
        }
        $soap = new SoapCurl($certificado);
        $soap->timeout(40);
        $tools->loadSoapClass($soap);

        return $tools;
    }
}
