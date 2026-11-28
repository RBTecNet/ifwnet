<?php

namespace App\NotaFiscal\Support;

use App\Models\Nfe;
use App\Models\NfeItem;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use NFePHP\Common\Exception\CertificateException;
use NFePHP\Common\Exception\InvalidXmlException;
use NFePHP\Common\Exception\SoapException;
use NFePHP\Common\Exception\ValidatorException;
use Throwable;

class MensagensEmissaoNfe
{
    public const INSTALACAO = 'Não foi possível preparar a emissão: faltam arquivos do módulo NF-e no servidor (NFE-ARQUIVOS). Solicite ao suporte a reparação da instalação. Depois, reenvie esta mesma nota.';

    public const FALHA_TECNICA = 'O envio da NF-e foi interrompido por um erro interno de processamento (NFE-INTERNO). Consulte a situação desta mesma nota antes de reenviar. Se o problema continuar, contate o suporte e informe o número da nota e essa referência.';

    public static function daFalha(Throwable $erro): string
    {
        if ($erro instanceof NfeGatewayException) {
            return $erro->getMessage();
        }
        if ($erro instanceof CertificateException || $erro instanceof DecryptException) {
            return 'Não foi possível utilizar o certificado A1 (NFE-CERTIFICADO). Confira o arquivo, a senha e a validade em Configurações → Integrações → Certificado digital antes de reenviar esta mesma nota.';
        }
        if ($erro instanceof SoapException || $erro instanceof ConnectionException || $erro instanceof \SoapFault) {
            return 'A comunicação com a SEFAZ não foi concluída (NFE-COMUNICACAO). Consulte a situação desta mesma nota antes de reenviar, pois o serviço pode ter recebido a solicitação. Confira a conexão e tente a consulta novamente mais tarde.';
        }
        if ($erro instanceof ValidatorException || $erro instanceof InvalidXmlException) {
            preg_match_all('/Element \'(?:\{[^}]+\})?([a-zA-Z][a-zA-Z0-9_]{0,29})\'/u', $erro->getMessage(), $campos);
            $nomes = array_slice(array_unique($campos[1] ?? []), 0, 5);
            $detalhe = $nomes === [] ? '' : ' Campos apontados: '.implode(', ', $nomes).'.';

            return 'O XML da NF-e não passou pela validação (NFE-XML).'.$detalhe.' Confira os dados do emitente, destinatário, itens e tributação. Se estiverem corretos, informe essa referência ao suporte.';
        }

        return self::FALHA_TECNICA;
    }

    public static function daNota(Nfe $nota): ?string
    {
        if ((string) $nota->codigo_retorno === '232') {
            return RejeicoesSefaz::traduzir('232', $nota->motivo_retorno);
        }

        $mensagem = $nota->motivo_amigavel;
        $falhaIcms = str_contains((string) $mensagem, 'tagICMS')
            || str_contains((string) $mensagem, 'O código fiscal')
            || str_contains((string) $mensagem, 'A classificação fiscal');
        if ($falhaIcms && $nota->status->isEditavel() && blank($nota->codigo_retorno)
            && blank($nota->recibo) && blank($nota->protocolo) && blank($nota->xml_path) && $nota->autorizada_em === null
            && $nota->regimeTributario() !== null && $nota->naturezaOperacao !== null
            && (string) $nota->naturezaOperacao->tenant_id === (string) $nota->tenant_id
            && $nota->itens->isNotEmpty()) {
            $destacaIcms = $nota->regimeTributario()->destacaIcms();
            $corrigida = $nota->itens->every(function (NfeItem $item) use ($nota, $destacaIcms): bool {
                if (CodigoTributarioIcms::erro((string) $item->cst_csosn, $destacaIcms) === null) {
                    return true;
                }

                return $item->produto !== null
                    && (string) $item->tenant_id === (string) $nota->tenant_id
                    && (string) $item->produto->tenant_id === (string) $nota->tenant_id
                    && ($destacaIcms || ((float) $item->icms_base === 0.0 && (float) $item->icms_aliquota === 0.0
                        && (float) $item->icms_valor === 0.0 && (float) $nota->valor_icms === 0.0 && (float) $nota->valor_icms_base === 0.0))
                    && CodigoTributarioIcms::erro(CodigoTributarioIcms::doProduto($item->produto, $nota->naturezaOperacao, $destacaIcms), $destacaIcms) === null;
            });
            if ($corrigida) {
                return 'A classificação fiscal foi corrigida no estoque. Reenvie esta mesma nota para atualizar os itens e gerar o XML novamente. O número e os valores da nota serão preservados.';
            }
        }
        if (str_contains((string) $mensagem, 'tagICMS')) {
            foreach ($nota->itens as $item) {
                if ($erro = CodigoTributarioIcms::erroDoItem($item, $nota->regimeTributario()?->destacaIcms() ?? false)) {
                    return $erro;
                }
            }
        }
        if (str_starts_with((string) $mensagem, 'O envio falhou por um problema técnico:')
            || str_starts_with((string) $mensagem, 'Não foi possível concluir o envio da NF-e por uma falha técnica.')) {
            return self::FALHA_TECNICA;
        }

        return $mensagem;
    }
}
