<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Fiscal;
use App\NotaNacional\Support\LeiauteDps;
use DOMDocument;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use RuntimeException;

class AssinarXmlDpsAction
{
    /**
     * Assina o XML da DPS com RSA-SHA256 / XMLDSIG envelopado.
     *
     * Recebe o XML como string, aplica a assinatura sobre o nó raiz
     * e retorna o XML assinado como string.
     *
     * @param  Cedente|null  $cedente  Cedente para busca dinâmica do certificado. Se null, usa config estática.
     */
    public function execute(string $xml, ?Cedente $cedente = null, string $elementoAssinado = 'infDPS'): string
    {
        $fiscal = $cedente?->fiscal;

        try {
            if ($fiscal instanceof Fiscal) {
                if (! $fiscal->possuiCertificadoValido()) {
                    throw new RuntimeException('O certificado digital do cedente não está pronto para uso. Verifique a validade e a senha no cadastro.');
                }

                $certPath = $fiscal->getCertificadoAbsolutePath();
                $certPassword = $fiscal->certificado_senha;

                Log::info('AUDIT_SIGN: Usando certificado do cedente', [
                    'cedente_id' => $fiscal->cedente_id,
                    'user_id' => auth()->id(),
                ]);
            } else {
                $certPath = trim((string) config('nfse_nacional.cert_path', ''));
                $certPassword = trim((string) config('nfse_nacional.cert_password', ''));
                Log::info('AUDIT_SIGN: Usando configuração global de certificado', [
                    'user_id' => auth()->id(),
                ]);
            }
        } catch (DecryptException $e) {
            Log::warning('AUDIT_SIGN: Falha ao descriptografar senha do certificado', [
                'cedente_id' => $fiscal?->cedente_id,
                'user_id' => auth()->id(),
                'erro_tipo' => class_basename($e),
            ]);
            throw new RuntimeException('O certificado deste cedente precisa ser recadastrado. A senha armazenada está em formato incompatível com o padrão atual de segurança. Reenvie o certificado e a senha no cadastro do cedente.', previous: $e);
        }

        if ($certPath === '') {
            throw new RuntimeException('Configuração cert_path ausente para assinar a DPS da NFS-e Nacional.');
        }

        Log::info('AUDIT_SIGN: Verificando disponibilidade do certificado', [
            'cedente_id' => $fiscal?->cedente_id,
            'user_id' => auth()->id(),
            'origem' => $fiscal instanceof Fiscal ? 'cedente' : 'config_global',
            'existe' => file_exists($certPath),
        ]);

        if (! file_exists($certPath)) {
            throw new RuntimeException('Arquivo de certificado não encontrado.');
        }

        $pfxConteudo = file_get_contents($certPath);

        if ($pfxConteudo === false) {
            throw new RuntimeException('Não foi possível ler o conteúdo do certificado.');
        }

        Log::info('AUDIT_SIGN: Iniciando leitura do certificado digital', [
            'cedente_id' => $fiscal?->cedente_id,
            'user_id' => auth()->id(),
        ]);

        if (! openssl_pkcs12_read($pfxConteudo, $certs, (string) $certPassword)) {
            Log::warning('AUDIT_SIGN: Falha ao ler certificado digital', [
                'cedente_id' => $fiscal?->cedente_id,
                'user_id' => auth()->id(),
                'erro_tipo' => 'pkcs12_read_failed',
            ]);

            throw new RuntimeException('Falha ao carregar o certificado PKCS12.');
        }

        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;

        if (! @$doc->loadXML($xml) || $doc->documentElement === null) {
            throw new RuntimeException('XML fiscal inválido para assinatura.');
        }

        $namespace = 'http://www.sped.fazenda.gov.br/nfse';
        $elemento = $doc->getElementsByTagNameNS($namespace, $elementoAssinado)->item(0);

        if (! $elemento instanceof \DOMElement) {
            throw new RuntimeException("Elemento {$elementoAssinado} não encontrado no XML fiscal para assinatura.");
        }

        $elemento->setIdAttribute('Id', true);

        $dsig = new XMLSecurityDSig('');
        $dsig->setCanonicalMethod(XMLSecurityDSig::EXC_C14N);

        $dsig->addReference(
            $elemento,
            XMLSecurityDSig::SHA256,
            ['http://www.w3.org/2000/09/xmldsig#enveloped-signature'],
            ['overwrite' => false, 'id_name' => 'Id'],
        );

        $privateKeyPem = $certs['pkey'];

        $objKey = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
        $objKey->loadKey($privateKeyPem, false);

        $dsig->sign($objKey);

        $dsig->add509Cert($certs['cert'], true);

        $dsig->appendSignature($doc->documentElement);

        (new LeiauteDps($doc->documentElement->getAttribute('versao')))->validar($doc);

        $xmlAssinado = $doc->saveXML();

        if ($xmlAssinado === false || $xmlAssinado === '') {
            throw new RuntimeException('Falha ao serializar o XML após assinatura.');
        }

        return $xmlAssinado;
    }
}
