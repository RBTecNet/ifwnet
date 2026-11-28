<?php

namespace App\NotaFiscal\Support;

use App\Models\NfeItem;
use App\Models\NfeNaturezaOperacao;
use App\Models\Produto;

/** Classificações para as quais o módulo dispõe de todos os campos de cálculo e XML. */
class CodigoTributarioIcms
{
    public static function doProduto(Produto $produto, NfeNaturezaOperacao $natureza, bool $destacaIcms): string
    {
        $override = trim((string) $produto->cst_csosn);

        if ($override !== '') {
            return $override;
        }

        return trim((string) ($destacaIcms ? ($natureza->cst_padrao ?? '00') : ($natureza->csosn_padrao ?? '102')));
    }

    public static function erro(string $codigo, bool $destacaIcms): ?string
    {
        $codigo = trim($codigo);
        $tipo = $destacaIcms ? 'CST' : 'CSOSN';
        $suportados = $destacaIcms ? ['00'] : ['102', '103', '300', '400'];

        if (in_array($codigo, $suportados, true)) {
            return null;
        }

        $reconhecidos = $destacaIcms
            ? ['00', '02', '10', '15', '20', '30', '40', '41', '50', '51', '53', '60', '61', '70', '90']
            : ['101', '102', '103', '201', '202', '203', '300', '400', '500', '900'];

        if (in_array($codigo, $reconhecidos, true)) {
            return "A classificação fiscal {$tipo} {$codigo} exige um cálculo de imposto que o sistema ainda não oferece. Confira essa operação com o responsável fiscal antes de emitir a nota.";
        }

        $exibicao = $codigo !== '' ? $codigo : '(não informado)';

        return "O código fiscal {$exibicao} não pode ser usado no regime tributário da empresa. Abra Estoque → Produtos e confira o campo CST / CSOSN. Confira também a classificação do tipo de venda escolhido. Corrija esses dados com a orientação do responsável fiscal antes de emitir a nota.";
    }

    public static function erroDoItem(NfeItem $item, bool $destacaIcms): ?string
    {
        $erro = self::erro((string) $item->cst_csosn, $destacaIcms);

        return $erro === null ? null : 'Não foi possível emitir a NF-e. Produto "'.$item->descricao.'" (item '.$item->ordem.'): '.$erro.' Após corrigir o cadastro, reenvie esta mesma nota para atualizar o código fiscal e gerar o XML novamente. O número da nota será preservado.';
    }
}
