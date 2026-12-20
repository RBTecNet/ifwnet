<?php

namespace App\NotaNacional\Support;

use DOMDocument;
use DOMXPath;

class NfseXmlMetadataExtractor
{
    /**
     * @return array{numero_nfse: ?string, codigo_verificacao: ?string, serie_nfse: ?string, chave_acesso: ?string, data_emissao: ?string}
     */
    public function extract(?string $xml): array
    {
        if (! is_string($xml) || trim($xml) === '') {
            return $this->emptyMetadata();
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml)) {
            return $this->emptyMetadata();
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('nfse', 'http://www.sped.fazenda.gov.br/nfse');

        $metadata = [
            'numero_nfse' => $this->firstNonEmpty($xpath, [
                '/nfse:NFSe/nfse:infNFSe/nfse:nNFSe',
                '//nfse:infNFSe/nfse:nNFSe',
                '//nfse:nNFSe',
                '//nNFSe',
                '//nfse:nNFSeMun',
                '//nNFSeMun',
            ]),
            'codigo_verificacao' => $this->firstNonEmpty($xpath, [
                '/nfse:NFSe/nfse:infNFSe/nfse:cDFSe',
                '//nfse:infNFSe/nfse:cDFSe',
                '//nfse:cDFSe',
                '//cDFSe',
                '//nfse:cVerifNFSeMun',
                '//cVerifNFSeMun',
            ]),
            'serie_nfse' => $this->firstNonEmpty($xpath, [
                '/nfse:NFSe/nfse:infNFSe/nfse:serie',
                '//nfse:serieNFS',
                '//serieNFS',
                '//nfse:serie',
                '//serie',
            ]),
            'chave_acesso' => $this->firstNonEmpty($xpath, [
                '/nfse:NFSe/nfse:infNFSe/@Id',
                '//nfse:infNFSe/@Id',
                '//infNFSe/@Id',
                '//nfse:chNFSe',
                '//chNFSe',
            ]),
            'data_emissao' => $this->firstNonEmpty($xpath, [
                '/nfse:NFSe/nfse:infNFSe/nfse:dhEmi',
                '//nfse:infNFSe/nfse:dhEmi',
                '//dhEmi',
                '/nfse:NFSe/nfse:infNFSe/nfse:dhProc',
                '//nfse:infNFSe/nfse:dhProc',
                '//dhProc',
            ]),
        ];
        if ($metadata['chave_acesso']) {
            $metadata['chave_acesso'] = preg_replace('/^NFS/', '', $metadata['chave_acesso']);
        }

        return $metadata;
    }

    public static function chaveValida(string $chave): bool
    {
        return preg_match('/^[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]$/D', $chave) === 1;
    }

    /**
     * Extrai o Id da DPS (atributo Id do elemento infDPS) do XML assinado da DPS.
     * Usado para reconciliar via GET /dps/{idDps} quando a SEFIN responde E0014 (DPS duplicada).
     */
    public function extractDpsId(?string $xml): ?string
    {
        if (! is_string($xml) || trim($xml) === '') {
            return null;
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml)) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('nfse', 'http://www.sped.fazenda.gov.br/nfse');

        return $this->firstNonEmpty($xpath, [
            '//nfse:infDPS/@Id',
            '//infDPS/@Id',
        ]);
    }

    /**
     * @return array{numero_nfse: ?string, codigo_verificacao: ?string, serie_nfse: ?string, chave_acesso: ?string, data_emissao: ?string}
     */
    private function emptyMetadata(): array
    {
        return [
            'numero_nfse' => null,
            'codigo_verificacao' => null,
            'serie_nfse' => null,
            'chave_acesso' => null,
            'data_emissao' => null,
        ];
    }

    /**
     * @param  array<int, string>  $expressions
     */
    private function firstNonEmpty(DOMXPath $xpath, array $expressions): ?string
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
}
