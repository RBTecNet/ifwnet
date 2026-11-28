<?php

namespace App\NotaNacional\Actions;

use DOMDocument;
use DOMElement;
use RuntimeException;

class GerarXmlDpsAction
{
    private const NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * @var array<string, string[]>
     */
    private const NODE_ATTRIBUTES = [
        'DPS' => ['versao'],
        'infDPS' => ['Id'],
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(array $payload): string
    {
        $dps = $payload['DPS'] ?? null;

        if (! is_array($dps)) {
            throw new RuntimeException('Payload da DPS inválido: bloco DPS ausente.');
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;

        $root = $document->createElementNS(self::NAMESPACE, 'DPS');
        $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttribute('xmlns:xsd', 'http://www.w3.org/2001/XMLSchema');
        $document->appendChild($root);

        $this->appendAssociativeNode($document, $root, 'DPS', $dps);

        $xml = $document->saveXML();

        if ($xml === false) {
            throw new RuntimeException('Falha ao gerar o XML da DPS.');
        }

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function appendAssociativeNode(DOMDocument $document, DOMElement $element, string $nodeName, array $data): void
    {
        foreach (self::NODE_ATTRIBUTES[$nodeName] ?? [] as $attributeName) {
            if (array_key_exists($attributeName, $data) && $data[$attributeName] !== null) {
                $element->setAttribute($attributeName, (string) $data[$attributeName]);
            }
        }

        foreach ($data as $key => $value) {
            if (in_array($key, self::NODE_ATTRIBUTES[$nodeName] ?? [], true)) {
                continue;
            }

            $this->appendValue($document, $element, (string) $key, $value);
        }
    }

    private function appendValue(DOMDocument $document, DOMElement $parent, string $nodeName, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (is_array($value)) {
            if ($this->isList($value)) {
                foreach ($value as $item) {
                    $child = $document->createElementNS(self::NAMESPACE, $nodeName);
                    $parent->appendChild($child);

                    if (is_array($item)) {
                        $this->appendAssociativeNode($document, $child, $nodeName, $item);
                    } else {
                        $child->appendChild($document->createTextNode((string) $item));
                    }
                }

                return;
            }

            $child = $document->createElementNS(self::NAMESPACE, $nodeName);
            $parent->appendChild($child);
            $this->appendAssociativeNode($document, $child, $nodeName, $value);

            return;
        }

        $child = $document->createElementNS(self::NAMESPACE, $nodeName);
        $child->appendChild($document->createTextNode((string) $value));
        $parent->appendChild($child);
    }

    /**
     * @param  array<int|string, mixed>  $value
     */
    private function isList(array $value): bool
    {
        return array_is_list($value);
    }
}
