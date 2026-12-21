<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\Nfe;
use App\Models\NfeConfiguracao;
use App\Models\NfeNaturezaOperacao;
use App\Models\Produto;
use App\NotaFiscal\DTO\PendenciaCadastro;
use App\NotaFiscal\DTO\RascunhoNfe;
use App\NotaFiscal\DTO\TributacaoOperacao;
use App\NotaFiscal\Exceptions\NfeNaoPodeSerEmitidaException;
use App\NotaFiscal\Services\NfeChecklistService;
use App\NotaFiscal\Services\TributacaoIcmsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transforma a escolha do usuario (para quem, o que, como recebe) numa nota pronta para enviar.
 *
 * Roda o checklist ANTES de qualquer coisa: se falta dado no cadastro ou o cenario e um dos que
 * o modulo nao sabe calcular, a nota nem chega a ser criada. Preferimos travar aqui, com uma
 * mensagem clara, a deixar a SEFAZ autorizar uma nota com imposto errado.
 *
 * A nota nasce como RASCUNHO e sem numero: numeracao so e consumida na transmissao.
 */
class MontarNfeAction
{
    public function __construct(
        private readonly NfeChecklistService $checklist,
        private readonly TributacaoIcmsResolver $tributacao,
    ) {}

    /** @return array{cedente: Cedente, cliente: Cliente, natureza: NfeNaturezaOperacao, configuracao: NfeConfiguracao, operacao: TributacaoOperacao} */
    public function validar(RascunhoNfe $rascunho): array
    {
        $cedente = Cedente::query()->with('fiscal', 'configuracaoNfe')->findOrFail($rascunho->cedenteId);
        $cliente = $rascunho->modelo === 65 && $rascunho->clienteId === null
            ? new Cliente(['uf' => $cedente->uf, 'indicador_ie' => 9])
            : Cliente::query()->findOrFail($rascunho->clienteId);
        $natureza = NfeNaturezaOperacao::query()->findOrFail($rascunho->naturezaOperacaoId);

        $configuracao = $cedente->configuracaoNfe;

        if ($configuracao === null || ! $configuracao->nfe_habilitada) {
            throw new NfeNaoPodeSerEmitidaException($this->checklist->doCedente($cedente));
        }

        if ($rascunho->modelo === 65) {
            if ((int) $cliente->indicadorInscricaoEstadual() !== 9 || strtoupper((string) $cliente->uf) !== strtoupper((string) $cedente->uf)
                || $natureza->exige_nota_referenciada || ! str_starts_with($natureza->cfop_dentro_estado, '5')) {
                throw ValidationException::withMessages(['modelo' => 'A NFC-e exige venda interna a consumidor final não contribuinte.']);
            }
        }

        $produtos = Produto::query()
            ->whereIn('id', array_column($rascunho->itens, 'produto_id'))
            ->get()
            ->keyBy('id');

        $pendencias = $this->reunirPendencias($cedente, $cliente, $natureza, $produtos->all(), $configuracao);

        if ($pendencias !== []) {
            throw new NfeNaoPodeSerEmitidaException($pendencias);
        }

        $itensParaTributar = [];

        foreach ($rascunho->itens as $item) {
            $produto = $produtos->get($item['produto_id']);

            if ($produto === null) {
                throw new NfeNaoPodeSerEmitidaException([new PendenciaCadastro('produto', (int) $item['produto_id'], 'O produto informado não foi encontrado nesta empresa.', 'Selecionar produto')]);
            }

            $itensParaTributar[] = [
                'produto' => $produto,
                'quantidade' => (float) $item['quantidade'],
                'valor_unitario' => (float) $item['valor_unitario'],
                'desconto' => (float) ($item['desconto'] ?? 0),
                'acrescimos' => ($item['valor_frete'] ?? 0) + ($item['valor_seguro'] ?? 0) + ($item['outras_despesas'] ?? 0),
            ];
        }

        $operacao = $this->tributacao->resolver(
            $configuracao,
            $cliente,
            $natureza,
            $itensParaTributar,
            (string) $cedente->uf,
        );

        return compact('cedente', 'cliente', 'natureza', 'configuracao', 'operacao');
    }

    public function execute(RascunhoNfe $rascunho): Nfe
    {
        [
            'cedente' => $cedente, 'cliente' => $cliente, 'natureza' => $natureza,
            'configuracao' => $configuracao, 'operacao' => $operacao,
        ] = $this->validar($rascunho);

        return DB::transaction(function () use ($rascunho, $cedente, $cliente, $natureza, $configuracao, $operacao): Nfe {
            $nfe = Nfe::query()->create([
                'cedente_id' => $cedente->id,
                'modelo' => $rascunho->modelo,
                'cliente_id' => $cliente->id,
                'natureza_operacao_id' => $natureza->id,
                'orcamento_id' => $rascunho->orcamentoId,
                'status' => NfeStatus::Rascunho,
                'ambiente' => $configuracao->ambiente_nfe,
                'serie' => $rascunho->serieNfce ?? $configuracao->serie,
                /**
                 * Gerado uma unica vez: e o que mantem a chave de acesso estavel entre reenvios.
                 * Se ele mudasse a cada tentativa, um reenvio apos timeout viraria uma SEGUNDA
                 * nota na Receita em vez de ser reconhecido como a mesma.
                 */
                'codigo_numerico' => str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
                'crt' => $configuracao->crt,
                'indicador_ie_destinatario' => $operacao->indicadorIeDestinatario,
                'destino_operacao' => $operacao->destinoOperacao,
                'consumidor_final' => $operacao->consumidorFinal,
                'cfop' => $operacao->cfop,
                'valor_produtos' => $operacao->valorProdutos(),
                'valor_desconto' => $operacao->valorDesconto(),
                'valor_frete' => $rascunho->valorFrete,
                'valor_seguro' => $rascunho->valorSeguro,
                'outras_despesas' => $rascunho->outrasDespesas,
                'valor_icms' => $operacao->valorIcms(),
                'valor_icms_base' => $operacao->valorIcmsBase(),
                'valor_total' => $operacao->valorTotal($rascunho->valorFrete + $rascunho->valorSeguro + $rascunho->outrasDespesas),
                'modalidade_frete' => $rascunho->modalidadeFrete,
                'informacoes_complementares' => $operacao->informacoesComplementares,
                'chave_referenciada' => $rascunho->chaveReferenciada,
                'user_id' => $rascunho->userId,
            ]);

            foreach ($operacao->itens as $item) {
                $entrada = $rascunho->itens[$item->ordem - 1];
                $nfe->itens()->create([
                    'valor_frete' => $entrada['valor_frete'] ?? 0,
                    'valor_seguro' => $entrada['valor_seguro'] ?? 0,
                    'outras_despesas' => $entrada['outras_despesas'] ?? 0,
                    'produto_id' => $item->produto->id,
                    'ordem' => $item->ordem,
                    'codigo' => $item->produto->codigo_interno ?? (string) $item->produto->id,
                    'descricao' => $item->produto->nome,
                    'ncm' => preg_replace('/\D/', '', (string) $item->produto->ncm),
                    'cest' => $item->produto->cest,
                    'gtin' => $item->produto->ean,
                    'unidade' => $item->produto->unidade?->value ?? 'UN',
                    'cfop' => $item->cfop,
                    'origem' => $item->origem,
                    'cst_csosn' => $item->cstCsosn,
                    'quantidade' => $item->quantidade,
                    'valor_unitario' => $item->valorUnitario,
                    'valor_desconto' => $item->valorDesconto,
                    'valor_total' => $item->valorTotal,
                    'icms_base' => $item->icmsBase,
                    'icms_aliquota' => $item->icmsAliquota,
                    'icms_valor' => $item->icmsValor,
                ]);
            }

            $nfe->pagamentos()->create([
                'forma' => $rascunho->formaPagamento,
                'integracao' => $rascunho->integracao,
                'a_prazo' => $rascunho->aPrazo,
                'valor' => $nfe->valor_total,
            ]);

            foreach ($rascunho->parcelas as $indice => $parcela) {
                $nfe->parcelas()->create([
                    'numero' => $indice + 1,
                    'vencimento' => $parcela['vencimento'],
                    'valor' => $parcela['valor'],
                ]);
            }

            return $nfe->fresh(['itens', 'pagamentos', 'parcelas']);
        });
    }

    /**
     * @param  array<int, Produto>  $produtos
     * @return array<int, PendenciaCadastro>
     */
    private function reunirPendencias(
        Cedente $cedente,
        Cliente $cliente,
        NfeNaturezaOperacao $natureza,
        array $produtos,
        NfeConfiguracao $configuracao,
    ): array {
        $pendencias = [
            ...$this->checklist->doCedente($cedente),
            ...($cliente->exists ? $this->checklist->doCliente($cliente) : []),
        ];

        foreach ($produtos as $produto) {
            $pendencias = [...$pendencias, ...$this->checklist->doProduto($produto)];
        }

        return [
            ...$pendencias,
            ...$this->checklist->bloqueiosDaOperacao($configuracao, $cliente, $natureza, (string) $cedente->uf, $produtos),
        ];
    }
}
