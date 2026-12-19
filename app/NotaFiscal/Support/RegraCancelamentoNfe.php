<?php

namespace App\NotaFiscal\Support;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Services\NfeXmlStorage;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Throwable;

class RegraCancelamentoNfe
{
    public function __construct(private readonly NfeXmlStorage $xmls) {}

    public function motivoBloqueio(Nfe $nota): ?string
    {
        if ($nota->status !== NfeStatus::Autorizada) {
            return 'A NF-e precisa ter sua autorização confirmada antes do cancelamento.';
        }
        if (blank($nota->chave_acesso) || blank($nota->protocolo)) {
            return 'NF-e sem chave ou protocolo de autorização confirmado.';
        }
        $autorizada = $nota->autorizada_em?->toImmutable();
        $xml = $this->xmls->ler($nota->xml_path);
        if (filled($xml)) {
            $dom = new DOMDocument;
            if (! @$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null) {
                return 'O XML da autorização precisa ser conferido antes de cancelar a NF-e.';
            }
            $xpath = new DOMXPath($dom);
            $protocolo = $xpath->query('//*[local-name()="protNFe"]/*[local-name()="infProt"]')->item(0);
            if ($protocolo !== null) {
                $chave = $xpath->evaluate('string(./*[local-name()="chNFe"])', $protocolo);
                $numero = $xpath->evaluate('string(./*[local-name()="nProt"])', $protocolo);
                $data = $xpath->evaluate('string(./*[local-name()="dhRecbto"])', $protocolo);
                if ($chave !== $nota->chave_acesso || $numero !== $nota->protocolo) {
                    return 'O protocolo do XML diverge da NF-e. Confira a autorização antes de cancelar.';
                }
                if (filled($data)) {
                    try {
                        $original = CarbonImmutable::parse($data);
                        $autorizada = $autorizada === null || $original->lessThan($autorizada) ? $original : $autorizada;
                    } catch (Throwable) {
                        return 'A data do protocolo da NF-e é inválida.';
                    }
                }
            }
        }
        if ($autorizada === null || $autorizada->isFuture()) {
            return 'A data e hora da autorização da NF-e precisam ser confirmadas antes de cancelar.';
        }
        if ($nota->modelo === 65 && now()->greaterThan($autorizada->addMinutes(30))) {
            return 'Prazo normal de 30 minutos da NFC-e encerrado.';
        }
        if (now()->greaterThan($autorizada->addHours(24))) {
            return 'Prazo normal de 24 horas da NF-e encerrado. O documento permanecerá ativo; o cancelamento extemporâneo depende do procedimento da UF emitente.';
        }

        return null;
    }
}
