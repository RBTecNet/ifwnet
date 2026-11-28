<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Support\CodigoTributarioIcms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AtualizarCodigosIcmsNfeAction
{
    public function execute(Nfe $nfe): void
    {
        $alteracoes = DB::transaction(function () use ($nfe): array {
            $nota = Nfe::query()->with('naturezaOperacao')->lockForUpdate()->findOrFail($nfe->id);
            if ((! $nota->status->isEditavel() && $nota->status !== NfeStatus::Transmitindo)
                || $nota->autorizada_em !== null || filled($nota->protocolo) || filled($nota->xml_path)
                || in_array((string) $nota->codigo_retorno, ['100', '150'], true)) {
                throw new NfeGatewayException('Esta nota já foi enviada e não permite atualizar a classificação fiscal dos itens.');
            }

            $regime = $nota->regimeTributario();
            if ($regime === null) {
                throw new NfeGatewayException('Confira o regime tributário da nota com o responsável fiscal antes de reenviar.');
            }
            $destacaIcms = $regime->destacaIcms();
            $itens = $nota->itens()->with('produto')->lockForUpdate()->get();
            $alteracoes = [];
            foreach ($itens as $item) {
                if (CodigoTributarioIcms::erro((string) $item->cst_csosn, $destacaIcms) === null) {
                    continue;
                }
                if ($item->produto === null || $nota->naturezaOperacao === null
                    || (string) $item->tenant_id !== (string) $nota->tenant_id
                    || (string) $item->produto->tenant_id !== (string) $nota->tenant_id
                    || (string) $nota->naturezaOperacao->tenant_id !== (string) $nota->tenant_id) {
                    throw new NfeGatewayException('Não foi possível atualizar o código fiscal do produto "'.$item->descricao.'". O produto ou o tipo de venda não está disponível. Contate o suporte antes de reenviar esta nota.');
                }
                if (filled($nota->recibo) || (! $destacaIcms && ((float) $item->icms_base !== 0.0
                    || (float) $item->icms_aliquota !== 0.0 || (float) $item->icms_valor !== 0.0
                    || (float) $nota->valor_icms !== 0.0 || (float) $nota->valor_icms_base !== 0.0))) {
                    throw new NfeGatewayException('Não foi possível atualizar automaticamente a classificação fiscal desta nota. Ela possui retorno de processamento ou valores de imposto que precisam ser conferidos pelo responsável fiscal. Contate o suporte antes de reenviar.');
                }
                $codigo = CodigoTributarioIcms::doProduto($item->produto, $nota->naturezaOperacao, $destacaIcms);
                $anterior = $item->cst_csosn;
                $item->cst_csosn = $codigo;
                if ($erro = CodigoTributarioIcms::erroDoItem($item, $destacaIcms)) {
                    throw new NfeGatewayException($erro);
                }
                $alteracoes[] = ['item_id' => $item->id, 'produto_id' => $item->produto_id, 'anterior' => $anterior, 'novo' => $codigo];
            }
            foreach ($alteracoes as $alteracao) {
                $itens->find($alteracao['item_id'])->update(['cst_csosn' => $alteracao['novo']]);
            }

            return $alteracoes;
        });

        foreach ($alteracoes as $alteracao) {
            Log::info('Código fiscal inválido da NF-e atualizado a partir do estoque', ['nfe_id' => $nfe->id, ...$alteracao]);
        }
    }
}
