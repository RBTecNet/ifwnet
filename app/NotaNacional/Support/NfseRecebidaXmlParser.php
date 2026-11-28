<?php

namespace App\NotaNacional\Support;

use DOMDocument;
use DOMXPath;

/**
 * Parser dos XMLs recebidos via distribuição de DFe por NSU (namespace nacional).
 *
 * Segue o estilo de {@see NfseXmlMetadataExtractor} (DOMDocument + DOMXPath, tolerante à
 * ausência de nós). Documentos sem tomador (tomador não identificado) não quebram o parse.
 */
class NfseRecebidaXmlParser
{
    private const NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * @return array{
     *     numero_nfse: ?string, serie_nfse: ?string, chave_acesso: ?string,
     *     codigo_verificacao: ?string, data_emissao: ?string,
     *     prestador_documento: ?string, prestador_nome: ?string,
     *     tomador_documento: ?string, tomador_nome: ?string,
     *     valor_servico: ?string, valor_iss: ?string, valor_liquido: ?string
     * }
     */
    public function parseNfse(string $xml): array
    {
        $xpath = $this->xpath($xml);

        if ($xpath === null) {
            return $this->emptyNfse();
        }

        return [
            'numero_nfse' => $this->first($xpath, [
                '//nfse:infNFSe/nfse:nNFSe',
                '//nfse:nNFSe',
            ]),
            'serie_nfse' => $this->first($xpath, [
                '//nfse:infDPS/nfse:serie',
                '//nfse:infNFSe/nfse:serie',
                '//nfse:serie',
            ]),
            'chave_acesso' => $this->chaveAcesso($xpath),
            'codigo_verificacao' => $this->first($xpath, [
                '//nfse:infNFSe/nfse:cDFSe',
                '//nfse:cDFSe',
            ]),
            'data_emissao' => $this->first($xpath, [
                '//nfse:infDPS/nfse:dhEmi',
                '//nfse:dhEmi',
                '//nfse:infNFSe/nfse:dhProc',
                '//nfse:dhProc',
            ]),
            'prestador_documento' => $this->first($xpath, [
                '//nfse:infDPS/nfse:prest/nfse:CNPJ',
                '//nfse:infDPS/nfse:prest/nfse:CPF',
                '//nfse:infNFSe/nfse:emit/nfse:CNPJ',
                '//nfse:infNFSe/nfse:emit/nfse:CPF',
            ]),
            'prestador_nome' => $this->first($xpath, [
                '//nfse:infNFSe/nfse:emit/nfse:xNome',
                '//nfse:infDPS/nfse:prest/nfse:xNome',
            ]),
            'tomador_documento' => $this->first($xpath, [
                '//nfse:infDPS/nfse:toma/nfse:CNPJ',
                '//nfse:infDPS/nfse:toma/nfse:CPF',
            ]),
            'tomador_nome' => $this->first($xpath, [
                '//nfse:infDPS/nfse:toma/nfse:xNome',
            ]),
            'valor_servico' => $this->first($xpath, [
                '//nfse:infDPS/nfse:valores/nfse:vServPrest/nfse:vServ',
                '//nfse:vServPrest/nfse:vServ',
                '//nfse:vServ',
            ]),
            'valor_iss' => $this->first($xpath, [
                '//nfse:tribMun/nfse:vISSQN',
                '//nfse:tribISSQN/nfse:vISSQN',
                '//nfse:vISSQN',
            ]),
            'valor_liquido' => $this->first($xpath, [
                '//nfse:infNFSe/nfse:valores/nfse:vLiq',
                '//nfse:vLiq',
            ]),
        ];
    }

    /**
     * @return array{
     *     codigo_evento: ?string, sequencia: ?string, data_evento: ?string,
     *     chave_acesso: ?string, motivo: ?string
     * }
     */
    public function parseEvento(string $xml): array
    {
        $xpath = $this->xpath($xml);

        if ($xpath === null) {
            return [
                'codigo_evento' => null,
                'sequencia' => null,
                'data_evento' => null,
                'chave_acesso' => null,
                'motivo' => null,
            ];
        }

        return [
            'codigo_evento' => $this->first($xpath, [
                '//nfse:infEvento/nfse:tpEvento',
                '//nfse:tpEvento',
            ]),
            'sequencia' => $this->first($xpath, [
                '//nfse:infEvento/nfse:nSeqEvento',
                '//nfse:nSeqEvento',
            ]),
            'data_evento' => $this->first($xpath, [
                '//nfse:infEvento/nfse:dhEvento',
                '//nfse:dhEvento',
            ]),
            'chave_acesso' => $this->soDigitos($this->first($xpath, [
                '//nfse:infEvento/nfse:chNFSe',
                '//nfse:chNFSe',
            ])),
            'motivo' => $this->first($xpath, [
                '//nfse:infEvento/nfse:xMotivo',
                '//nfse:xMotivo',
            ]),
        ];
    }

    private function chaveAcesso(DOMXPath $xpath): ?string
    {
        $valor = $this->first($xpath, [
            '//nfse:infNFSe/@Id',
            '//nfse:chNFSe',
        ]);

        return $this->soDigitos($valor);
    }

    private function soDigitos(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $valor) ?? '';

        return $digitos === '' ? null : $digitos;
    }

    private function xpath(string $xml): ?DOMXPath
    {
        if (trim($xml) === '') {
            return null;
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml)) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('nfse', self::NAMESPACE);

        return $xpath;
    }

    /**
     * @param  array<int, string>  $expressions
     */
    private function first(DOMXPath $xpath, array $expressions): ?string
    {
        foreach ($expressions as $expression) {
            $nodes = $xpath->evaluate($expression);

            if ($nodes instanceof \DOMNodeList && $nodes->length > 0) {
                $value = trim((string) $nodes->item(0)?->nodeValue);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * @return array{
     *     numero_nfse: null, serie_nfse: null, chave_acesso: null, codigo_verificacao: null,
     *     data_emissao: null, prestador_documento: null, prestador_nome: null,
     *     tomador_documento: null, tomador_nome: null, valor_servico: null,
     *     valor_iss: null, valor_liquido: null
     * }
     */
    private function emptyNfse(): array
    {
        return [
            'numero_nfse' => null,
            'serie_nfse' => null,
            'chave_acesso' => null,
            'codigo_verificacao' => null,
            'data_emissao' => null,
            'prestador_documento' => null,
            'prestador_nome' => null,
            'tomador_documento' => null,
            'tomador_nome' => null,
            'valor_servico' => null,
            'valor_iss' => null,
            'valor_liquido' => null,
        ];
    }
}
