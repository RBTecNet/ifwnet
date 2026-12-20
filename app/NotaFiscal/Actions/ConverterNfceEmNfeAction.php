<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\Models\NfeItem;
use App\NotaFiscal\DTO\RascunhoNfe;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ConverterNfceEmNfeAction
{
    public function __construct(
        private readonly MontarNfeAction $montar,
        private readonly CancelarNfeAction $cancelar,
    ) {}

    public function execute(Nfe $nfce, int $clienteId, int $usuarioId, ?string $justificativa): Nfe
    {
        if ($nfce->status === NfeStatus::Autorizada) {
            abort_if($justificativa === null, 409, 'A NFC-e está autorizada. Confirme o cancelamento e a ausência de circulação antes de converter.');

            $rascunho = $this->rascunho($nfce, $clienteId, $usuarioId);
            $operacao = $this->montar->validar($rascunho)['operacao'];
            $this->conferirTotal($nfce, $operacao->valorTotal());

            /** O cancelamento confirmado pela SEFAZ precisa sobreviver a uma falha local na criação da NF-e. */
            $evento = $this->cancelar->execute($nfce, $justificativa, $usuarioId);
            abort_unless($evento->status === NfeEvento::STATUS_REGISTRADO, 409,
                "Cancelamento sem confirmação da SEFAZ ({$evento->codigo_retorno}). Nenhuma NF-e foi criada.");
        }

        return DB::transaction(function () use ($nfce, $clienteId, $usuarioId): Nfe {
            $origem = Nfe::query()->lockForUpdate()->findOrFail($nfce->id);
            $existente = Nfe::withTrashed()->where('nfce_origem_id', $origem->id)->value('id');
            abort_if($existente !== null, 409, "Esta NFC-e já originou a NF-e de ID {$existente}.");

            if ($origem->status === NfeStatus::Rascunho) {
                abort_if($origem->numero !== null || $origem->chave_acesso || $origem->xml_path || $origem->transmitida_em
                    || $origem->recibo || $origem->protocolo, 409, 'O rascunho já teve tentativa de emissão. Reconcilie a NFC-e antes de prosseguir.');
            } elseif ($origem->status === NfeStatus::Cancelada) {
                $confirmado = $origem->eventos()
                    ->where('tipo', NfeEvento::TIPO_CANCELAMENTO)
                    ->where('status', NfeEvento::STATUS_REGISTRADO)
                    ->whereIn('codigo_retorno', CancelarNfeAction::CODIGOS_CONFIRMADOS)
                    ->exists();
                abort_unless($confirmado, 409, 'Não há confirmação de cancelamento da NFC-e.');
            } else {
                abort(409, 'O estado atual da NFC-e não permite conversão.');
            }

            $nota = $this->montar->execute($this->rascunho($origem, $clienteId, $usuarioId));
            abort_unless($nota->ambiente === $origem->ambiente, 409, 'O ambiente da empresa mudou.');
            $this->conferirTotal($origem, $nota->valor_total);
            $nota->project_id = $origem->project_id;
            $nota->nfce_origem_id = $origem->id;
            $nota->save();

            if ($origem->status === NfeStatus::Rascunho) {
                $origem->update(['status' => NfeStatus::Convertida]);
            }

            return $nota;
        });
    }

    private function conferirTotal(Nfe $origem, float|string $valor): void
    {
        abort_unless(bccomp($origem->valor_total, number_format((float) $valor, 2, '.', ''), 2) === 0,
            409, 'O total da NF-e diverge do valor original da venda.');
    }

    private function rascunho(Nfe $origem, int $clienteId, int $usuarioId): RascunhoNfe
    {
        abort_unless($origem->modelo === 65, 422, 'Somente NFC-e modelo 65 pode ser convertida.');
        $origem->loadMissing(['cedente.configuracaoNfe', 'itens', 'pagamentos', 'parcelas', 'naturezaOperacao']);
        abort_unless($origem->cedente->configuracaoNfe?->ambiente_nfe === $origem->ambiente, 409,
            'O ambiente fiscal da empresa deve corresponder ao da NFC-e.');
        if ($origem->cliente_id !== null && (int) $origem->cliente_id !== $clienteId) {
            throw ValidationException::withMessages(['cliente_id' => 'Informe o mesmo cliente identificado na NFC-e.']);
        }
        abort_if($origem->itens->isEmpty() || $origem->pagamentos->count() !== 1 || $origem->parcelas->isNotEmpty()
            || $origem->chave_referenciada || $origem->naturezaOperacao->exige_nota_referenciada
            || (float) $origem->valor_frete !== 0.0, 409, 'Dados da venda incompatíveis com a conversão.');
        $pagamento = $origem->pagamentos->first();
        abort_if($pagamento->a_prazo || bccomp($pagamento->valor, $origem->valor_total, 2) !== 0, 409, 'Pagamento incompatível com a venda.');

        return new RascunhoNfe(
            cedenteId: $origem->cedente_id,
            clienteId: $clienteId,
            naturezaOperacaoId: $origem->natureza_operacao_id,
            itens: $origem->itens->map(static fn (NfeItem $item): array => [
                'produto_id' => $item->produto_id,
                'quantidade' => (float) $item->quantidade,
                'valor_unitario' => (float) $item->valor_unitario,
                'desconto' => (float) $item->valor_desconto,
            ])->all(),
            formaPagamento: $pagamento->forma,
            orcamentoId: $origem->orcamento_id,
            userId: $usuarioId,
            modelo: 55,
            integracao: $pagamento->integracao,
        );
    }
}
