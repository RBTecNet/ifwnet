<?php

namespace App\NotaNacional\Support;

use App\Models\Cedente;
use App\Models\Nfse;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

/**
 * Fonte única do ambiente da NFS-e Nacional.
 *
 * O ambiente vale por EMITENTE (`Fiscal.ambiente_nfse`) — é ele que decide para qual
 * endpoint o `NotaNacionalApiClient` transmite. Quando o `tpAmb` da DPS era lido de
 * `config('nfse_nacional.ambiente')` (env global, default homologação), uma empresa
 * configurada em produção enviava DPS de homologação para o endpoint de produção e a
 * SEFIN recusava com E0006 ("ambiente informado diverge do ambiente de recebimento").
 *
 * A configuração global permanece apenas como fallback para emitente sem cadastro fiscal.
 */
class AmbienteNfse
{
    public static function paraCedente(?Cedente $cedente): string
    {
        $cedente?->loadMissing('fiscal');

        $ambiente = trim((string) ($cedente?->fiscal?->ambiente_nfse ?? ''));

        if ($ambiente === '') {
            $ambiente = trim((string) config('nfse_nacional.ambiente', 'homologacao'));
        }

        return strtolower($ambiente) === 'producao' ? 'producao' : 'homologacao';
    }

    /**
     * Código do ambiente aceito pela SEFIN: 1 = produção, 2 = homologação.
     */
    public static function tpAmb(?Cedente $cedente): int
    {
        return self::paraCedente($cedente) === 'producao' ? 1 : 2;
    }

    public static function paraNota(Nfse $nfse, ?Cedente $cedente): string
    {
        $ambienteXml = null;
        if (filled($nfse->xml_assinado)) {
            $xml = new DOMDocument;
            if (! @$xml->loadXML($nfse->xml_assinado, LIBXML_NONET)) {
                throw new InvalidArgumentException('O XML assinado desta NFS-e é inválido. Confira a nota antes de continuar.');
            }
            $tpAmb = (new DOMXPath($xml))->evaluate('string(//*[local-name()="infDPS"]/*[local-name()="tpAmb"])');
            $ambienteXml = match ($tpAmb) {
                '1' => 'producao', '2' => 'homologacao', '' => null,
                default => throw new InvalidArgumentException('O ambiente do XML assinado desta NFS-e é inválido.'),
            };
        }

        if (filled($nfse->ambiente) && ! in_array($nfse->ambiente, ['homologacao', 'producao'], true)) {
            throw new InvalidArgumentException('O ambiente gravado nesta NFS-e é inválido. Confira a nota antes de continuar.');
        }

        if (filled($nfse->ambiente) && $ambienteXml !== null && $nfse->ambiente !== $ambienteXml) {
            throw new InvalidArgumentException('O ambiente desta NFS-e difere do XML assinado. Confira a nota antes de continuar.');
        }

        return $nfse->ambiente ?: ($ambienteXml ?? self::paraCedente($cedente));
    }
}
