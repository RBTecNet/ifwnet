<?php

namespace App\NotaFiscal\Support;

use App\Models\Nfe;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Services\NfeXmlStorage;
use NFePHP\DA\NFe\Danfce;
use NFePHP\DA\NFe\Danfe;

/**
 * Gera o DANFE: a folha impressa que acompanha a mercadoria.
 *
 * O DANFE nao e a nota — a nota e o XML autorizado. O PDF e so a representacao dele, e por isso
 * e gerado A PARTIR do XML guardado, nunca remontado dos dados do banco: se alguem editasse um
 * cadastro depois, o papel passaria a contar uma historia diferente do documento oficial.
 */
class DanfeGenerator
{
    public function __construct(private readonly NfeXmlStorage $armazenamento) {}

    public function gerar(Nfe $nfe): string
    {
        return $this->gerarDeCaminho($nfe->xml_path, $nfe->modelo ?? 55);
    }

    /**
     * A nota de compra tambem tem DANFE, e ela nao e um `Nfe` nosso: e o XML que a Receita
     * entregou. O papel sai do mesmo lugar — do XML autorizado — venha ele de onde vier.
     */
    public function gerarDeCaminho(?string $caminho, int $modelo = 55): string
    {
        $xml = $this->armazenamento->ler($caminho);

        if ($xml === null) {
            throw new NfeGatewayException('O arquivo desta nota ainda não está disponível para impressão.');
        }

        try {
            if ($modelo === 65) {
                return (new Danfce($xml))->render();
            }

            $danfe = new Danfe($xml);
            $danfe->debugMode(false);
            $danfe->setDefaultFont('times');

            return $danfe->render();
        } catch (\Throwable $e) {
            throw new NfeGatewayException('Não foi possível gerar o PDF desta nota: '.$e->getMessage());
        }
    }

    public function nomeArquivo(Nfe $nfe): string
    {
        $chave = $nfe->chave_acesso ?? "nota-{$nfe->id}";

        return "danfe-{$chave}.pdf";
    }
}
