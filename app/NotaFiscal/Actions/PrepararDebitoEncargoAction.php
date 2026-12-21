<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\AmbienteNfe;
use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\TributacaoEncargos;
use App\Services\Fiscal\EncargosService;
use Illuminate\Support\Facades\DB;

final class PrepararDebitoEncargoAction
{
    public function __construct(
        private readonly TributacaoEncargos $tributacao,
        private readonly NfeXmlStorage $xmls,
    ) {}

    /** @param list<array<string, mixed>> $declarados */
    public function execute(Nfe $origem, int $id, int $usuario, array $declarados): Nfe
    {
        return DB::transaction(function () use ($origem, $id, $usuario, $declarados): Nfe {
            $encargo = DB::table('encargos')->where('id', $id)->where('tipo_documento', 'nfe')
                ->where('documento_id', $origem->id)->lockForUpdate()->first();
            abort_unless($encargo, 404);
            $venda = $this->validarOrigem($encargo);
            abort_if(Nfe::withTrashed()->where('encargo_id', $id)->exists(), 409, 'Já existe nota de débito para este encargo.');
            $rateio = array_filter(json_decode($encargo->rateio, true, 16, JSON_THROW_ON_ERROR),
                static fn (array $parte): bool => bccomp($parte['total'], '0', 2) > 0);
            abort_if(! $rateio, 422, 'Esta parte do recebimento não gerou encargos.');
            $itens = $this->tributacao->calcular($venda, array_values($rateio), $declarados, $encargo->data_recebimento);
            $total = EncargosService::reais($encargo->encargos_centavos);
            $base = '0.00';
            foreach ($itens as $item) {
                $base = bcadd($base, $item['base'], 2);
            }
            $nota = new Nfe;
            $nota->fill($venda->only(['project_id', 'cedente_id', 'cliente_id', 'natureza_operacao_id', 'ambiente', 'serie',
                'crt', 'indicador_ie_destinatario', 'destino_operacao', 'consumidor_final', 'cfop']));
            $nota->fill([
                'modelo' => 55, 'user_id' => $usuario, 'status' => NfeStatus::Rascunho,
                'codigo_numerico' => str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
                'valor_produtos' => $base, 'valor_total' => $total, 'modalidade_frete' => 9,
                'informacoes_complementares' => 'Multa e juros de mora da NF-e '.$venda->chave_acesso,
            ]);
            $nota->encargo_id = $id;
            $nota->dados_debito = [
                'chave' => $venda->chave_acesso, 'data' => $encargo->data_recebimento,
                'emitente' => $venda->cedente->cnpj, 'destinatario' => $venda->cliente->documentoNumerico(),
                'itens' => $itens,
            ];
            $nota->save();
            $anteriores = $venda->itens->keyBy('ordem');
            foreach ($itens as $indice => $parte) {
                $original = $anteriores->get($parte['item']);
                abort_unless($original, 409, 'O item original não foi localizado.');
                $nota->itens()->create($original->only(['produto_id', 'codigo', 'descricao', 'ncm', 'cest', 'gtin',
                    'unidade', 'cfop', 'origem', 'cst_csosn']) + [
                        'ordem' => $indice + 1, 'quantidade' => 1, 'valor_unitario' => $parte['base'],
                        'valor_total' => $parte['base'],
                    ]);
            }
            $nota->pagamentos()->create(['forma' => '90', 'a_prazo' => false, 'valor' => '0.00']);

            return $nota->fresh(['itens', 'pagamentos']);
        });
    }

    public function validarTransmissao(Nfe $nota): void
    {
        $encargo = DB::table('encargos')->where('id', $nota->encargo_id)->lockForUpdate()->first();
        $origem = $this->validarOrigem($encargo);
        abort_unless($nota->dados_debito['chave'] === $origem->chave_acesso
            && $nota->ambiente === $origem->ambiente && $nota->cedente_id === $origem->cedente_id
            && $nota->dados_debito['emitente'] === $origem->cedente->cnpj
            && $nota->dados_debito['destinatario'] === $origem->cliente->documentoNumerico(),
            409, 'A origem ou o cadastro das partes mudou após preparar o débito.');
        if ($nota->ambiente === AmbienteNfe::Producao) {
            abort_unless(config('fiscal.debito_encargos_producao'), 409, 'A transmissão de notas de débito em produção está desabilitada.');
            abort_unless($this->xmls->existe($origem->xml_path) && $origem->cedente->configuracaoNfe->ambiente_nfe === AmbienteNfe::Producao,
                409, 'Confira o XML original e a habilitação da empresa em produção.');
        }
    }

    private function validarOrigem(object $encargo): Nfe
    {
        abort_unless($encargo->situacao === 'ativo', 409, 'O encargo não está ativo.');
        $origem = Nfe::with(['cedente.configuracaoNfe', 'cliente', 'itens'])->lockForUpdate()->findOrFail($encargo->documento_id);
        abort_unless($origem->modelo === 55 && $origem->status === NfeStatus::Autorizada && $origem->encargo_id === null
            && $origem->cedente_id === $encargo->cedente_id && $origem->ambiente->value === $encargo->ambiente
            && $origem->chave_acesso === $encargo->chave_origem && preg_match('/^\d{20}55\d{22}$/D', $origem->chave_acesso)
            && $origem->cliente !== null && $origem->cedente->configuracaoNfe?->nfe_habilitada,
            409, 'É necessária NF-e modelo 55 autorizada, com cliente e emitente habilitados.');
        abort_if($origem->eventos()->where('tipo', 'cancelamento')->where('status', 'pendente')->exists(),
            409, 'Há cancelamento pendente para a venda original.');

        return $origem;
    }
}
