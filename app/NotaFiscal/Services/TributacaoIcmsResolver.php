<?php

namespace App\NotaFiscal\Services;

use App\Enums\Fiscal\OrigemMercadoria;
use App\Models\Cliente;
use App\Models\IcmsAliquota;
use App\Models\NfeConfiguracao;
use App\Models\NfeNaturezaOperacao;
use App\Models\Produto;
use App\NotaFiscal\DTO\PendenciaCadastro;
use App\NotaFiscal\DTO\TributacaoItem;
use App\NotaFiscal\DTO\TributacaoOperacao;
use App\NotaFiscal\Exceptions\NfeNaoPodeSerEmitidaException;
use App\NotaFiscal\Support\CodigoTributarioIcms;

/**
 * Decide o imposto da nota — a parte que o usuario NUNCA deveria precisar entender.
 *
 * Recebe o que o usuario escolheu (para quem, o que, que tipo de venda) e devolve os codigos e
 * valores que a SEFAZ exige. Toda a regra tributaria da primeira versao vive aqui, num lugar so,
 * justamente porque errar aqui custa dinheiro de verdade para a empresa.
 *
 * O que esta versao sabe fazer:
 * - Simples Nacional e MEI: nao destacam ICMS, usam os codigos CSOSN.
 * - Regime Normal: destaca ICMS, usa os codigos CST e a aliquota do estado.
 * - Venda dentro do estado usa a aliquota interna; para fora do estado, 4%, 7% ou 12% conforme
 *   a lei manda.
 *
 * O que ela NAO sabe (e por isso bloqueia antes de emitir): substituicao tributaria, IPI e a
 * partilha do ICMS com o estado de destino (DIFAL).
 */
class TributacaoIcmsResolver
{
    /**
     * Estados do Sul e Sudeste (menos o Espirito Santo) cobram 7% ao vender para o Norte,
     * Nordeste, Centro-Oeste e ES; nos demais casos a aliquota interestadual e 12%.
     */
    private const SUL_SUDESTE_EXCETO_ES = ['SP', 'RJ', 'MG', 'PR', 'SC', 'RS'];

    private const NORTE_NORDESTE_CENTRO_OESTE_E_ES = [
        'AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'PA',
        'PB', 'PE', 'PI', 'RN', 'RO', 'RR', 'SE', 'TO',
    ];

    /**
     * @param  array<int, array{produto: Produto, quantidade: float, valor_unitario: float, desconto: float, acrescimos?: float}>  $itens
     */
    public function resolver(
        NfeConfiguracao $configuracao,
        Cliente $cliente,
        NfeNaturezaOperacao $natureza,
        array $itens,
        string $ufEmitente,
    ): TributacaoOperacao {
        $ufEmitente = strtoupper(trim($ufEmitente));
        $ufDestino = strtoupper(trim((string) $cliente->uf));

        $interestadual = $ufDestino !== '' && $ufDestino !== $ufEmitente;
        $cfop = $natureza->cfopPara($ufEmitente, $ufDestino);

        $regime = $configuracao->regimeTributario();
        $indicadorIe = $cliente->indicadorInscricaoEstadual();

        /**
         * "Consumidor final" e quem compra para usar, nao para revender. Quem nao tem inscricao
         * estadual (indicador 9) por definicao nao revende.
         */
        $consumidorFinal = $indicadorIe !== 1;

        $itensTributados = [];

        foreach ($itens as $indice => $item) {
            $itensTributados[] = $this->tributarItem(
                $item,
                $indice + 1,
                $configuracao,
                $natureza,
                $cfop,
                $ufEmitente,
                $ufDestino,
                $interestadual,
                $regime?->destacaIcms() ?? false,
            );
        }

        return new TributacaoOperacao(
            cfop: $cfop,
            /** 1 = dentro do estado, 2 = para outro estado. */
            destinoOperacao: $interestadual ? 2 : 1,
            indicadorIeDestinatario: $indicadorIe,
            consumidorFinal: $consumidorFinal,
            itens: $itensTributados,
            informacoesComplementares: $this->informacoesComplementares($configuracao, $natureza),
        );
    }

    /**
     * @param  array{produto: Produto, quantidade: float, valor_unitario: float, desconto: float, acrescimos?: float}  $item
     */
    private function tributarItem(
        array $item,
        int $ordem,
        NfeConfiguracao $configuracao,
        NfeNaturezaOperacao $natureza,
        string $cfop,
        string $ufEmitente,
        string $ufDestino,
        bool $interestadual,
        bool $destacaIcms,
    ): TributacaoItem {
        $produto = $item['produto'];

        $quantidade = round((float) $item['quantidade'], 4);
        $valorUnitario = round((float) $item['valor_unitario'], 4);
        $desconto = round((float) ($item['desconto'] ?? 0), 2);

        $valorBruto = round($quantidade * $valorUnitario, 2);
        $valorTotal = round($valorBruto - $desconto, 2);

        $origem = $produto->origem ?? OrigemMercadoria::Nacional;

        /**
         * O produto pode carregar um codigo tributario proprio (caso raro, cadastrado a mao).
         * Quando ele existe, manda; quando nao, vale o padrao do tipo de venda escolhido.
         */
        $codigoTributario = $this->codigoTributario($produto, $natureza, $destacaIcms);

        if (! $destacaIcms) {
            return new TributacaoItem(
                ordem: $ordem,
                produto: $produto,
                cfop: $cfop,
                origem: $origem,
                cstCsosn: $codigoTributario,
                quantidade: $quantidade,
                valorUnitario: $valorUnitario,
                valorDesconto: $desconto,
                valorTotal: $valorTotal,
                icmsBase: 0.0,
                icmsAliquota: 0.0,
                icmsValor: 0.0,
            );
        }

        $aliquota = $this->aliquotaIcms($origem, $ufEmitente, $ufDestino, $interestadual);

        /**
         * O desconto reduz a base de calculo: o imposto incide sobre o que o cliente realmente
         * paga, nao sobre o preco de tabela.
         */
        $base = round($valorTotal + ($item['acrescimos'] ?? 0), 2);
        $valorIcms = round($base * $aliquota / 100, 2);

        return new TributacaoItem(
            ordem: $ordem,
            produto: $produto,
            cfop: $cfop,
            origem: $origem,
            cstCsosn: $codigoTributario,
            quantidade: $quantidade,
            valorUnitario: $valorUnitario,
            valorDesconto: $desconto,
            valorTotal: $valorTotal,
            icmsBase: $base,
            icmsAliquota: $aliquota,
            icmsValor: $valorIcms,
        );
    }

    /**
     * CSOSN para quem e do Simples; CST para quem e do Regime Normal.
     */
    private function codigoTributario(Produto $produto, NfeNaturezaOperacao $natureza, bool $destacaIcms): string
    {
        $codigo = CodigoTributarioIcms::doProduto($produto, $natureza, $destacaIcms);
        if ($erro = CodigoTributarioIcms::erro($codigo, $destacaIcms)) {
            throw new NfeNaoPodeSerEmitidaException([new PendenciaCadastro(
                'produto', $produto->id, 'Produto "'.$produto->nome.'": '.$erro,
                'Conferir classificação fiscal do produto', $produto->nome,
            )]);
        }

        return $codigo;
    }

    /**
     * Aliquota de ICMS aplicavel ao item.
     */
    private function aliquotaIcms(
        OrigemMercadoria $origem,
        string $ufEmitente,
        string $ufDestino,
        bool $interestadual,
    ): float {
        if (! $interestadual) {
            $aliquota = IcmsAliquota::query()->where('uf', $ufEmitente)->value('aliquota_interna');

            if ($aliquota === null) {
                throw new \InvalidArgumentException('Configure a alíquota interna do ICMS para a UF emitente.');
            }

            return (float) $aliquota;
        }

        /**
         * Mercadoria importada paga 4% em qualquer venda interestadual (Resolucao do Senado
         * 13/2012). Note que nem toda importada entra na regra — as sem similar nacional ficam
         * de fora, e quem sabe disso e o proprio enum.
         */
        if ($origem->sujeitaAliquotaInterestadual4()) {
            return 4.0;
        }

        $saiDoSulSudeste = in_array($ufEmitente, self::SUL_SUDESTE_EXCETO_ES, true);
        $vaiParaNorteNordesteCentroOesteOuEs = in_array($ufDestino, self::NORTE_NORDESTE_CENTRO_OESTE_E_ES, true);

        return $saiDoSulSudeste && $vaiParaNorteNordesteCentroOesteOuEs ? 7.0 : 12.0;
    }

    /**
     * Texto que vai no rodape da nota. O Simples e obrigado por lei a avisar que a nota nao gera
     * credito de imposto para quem compra.
     */
    private function informacoesComplementares(NfeConfiguracao $configuracao, NfeNaturezaOperacao $natureza): string
    {
        $partes = [];

        if (! ($configuracao->regimeTributario()?->destacaIcms() ?? false)) {
            $partes[] = 'Documento emitido por ME ou EPP optante pelo Simples Nacional. Não gera direito a crédito fiscal de ICMS/ISS/IPI.';
        }

        if (filled($natureza->informacoes_complementares)) {
            $partes[] = trim((string) $natureza->informacoes_complementares);
        }

        if (filled($configuracao->informacoes_complementares)) {
            $partes[] = trim((string) $configuracao->informacoes_complementares);
        }

        return implode(' ', $partes);
    }
}
