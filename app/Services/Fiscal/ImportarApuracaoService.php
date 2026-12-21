<?php

namespace App\Services\Fiscal;

use App\Models\Cedente;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ImportarApuracaoService
{
    public function __construct(private readonly ArquivoApuracao $arquivo) {}

    public function manual(Cedente $empresa, string $ambiente, string $tributo, string $recurso, UploadedFile $arquivo, int $partes): int
    {
        return DB::transaction(function () use ($empresa, $ambiente, $tributo, $recurso, $arquivo, $partes): int {
            $id = DB::table('tributo_coletas')->insertGetId([
                'cedente_id' => $empresa->id, 'raiz' => substr($empresa->cnpj, 0, 8),
                'ambiente' => $ambiente, 'tributo' => $tributo, 'recurso' => $recurso,
                'fonte' => 'arquivo', 'status' => 'importando', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $consumidor = null;
            if ($tributo === 'cbs') {
                $credencial = DB::table('tributo_credenciais')->where('cedente_id', $empresa->id)
                    ->where('raiz', substr($empresa->cnpj, 0, 8))->where('ambiente', $ambiente)->value('credencial');
                if ($credencial) {
                    $consumidor = json_decode(Crypt::decryptString($credencial), true, 8, JSON_THROW_ON_ERROR)['ni_consumidor'];
                }
            }
            $this->importar($id, $this->arquivo->partes($arquivo, $partes), $arquivo->getContent(), $consumidor);

            return $id;
        });
    }

    /** @param iterable<string> $partes */
    public function importar(int $id, iterable $partes, string $original, ?string $consumidor = null): void
    {
        DB::transaction(function () use ($id, $partes, $original, $consumidor): void {
            $coleta = DB::table('tributo_coletas')->where('id', $id)->lockForUpdate()->first();
            if ($coleta->status === 'concluida') {
                return;
            }
            $empresa = Cedente::query()->lockForUpdate()->findOrFail($coleta->cedente_id);
            abort_unless(substr($empresa->cnpj, 0, 8) === $coleta->raiz, 409, 'A raiz da empresa foi alterada.');
            $nomes = [];
            $quantidade = 0;
            $operacoes = [];
            foreach ($partes as $json) {
                $dados = $this->arquivo->ler($json, $coleta->tributo === 'cbs' ? $coleta->recurso : null);
                if ($coleta->tributo === 'cbs') {
                    if ($dados['ni'] !== $coleta->raiz || ($consumidor !== null && $dados['niConsumidor'] !== $consumidor)
                        || ($coleta->tiquete !== null && $dados['tiqueteSolicitacao'] !== $coleta->tiquete)) {
                        throw ValidationException::withMessages(['arquivo' => 'Raiz, consumidor ou tíquete divergente da coleta CBS.']);
                    }
                    $quantidade += $this->cbs($coleta, $dados);
                } else {
                    $nome = data_get($dados, 'header.nomearquivo');
                    if (! is_string($nome) || $nome === '' || isset($nomes[$nome])) {
                        throw ValidationException::withMessages(['arquivo' => 'Parte IBS sem nome ou duplicada.']);
                    }
                    $nomes[$nome] = true;
                    $quantidade += $this->ibs($coleta, $dados, $operacoes);
                }
            }
            DB::table('tributo_coletas')->where('id', $id)->update([
                'status' => 'concluida', 'registros' => $quantidade, 'proxima_consulta' => null, 'erro' => null,
                'sha256' => hash('sha256', $original), 'arquivo' => Crypt::encryptString($original),
                'concluida_em' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** @param array<string, mixed> $dados */
    private function cbs(object $coleta, array $dados): int
    {
        $quantidade = 0;
        $gerado = $this->instante($dados['geradoEm']);
        foreach ($dados['apuracao'] as $periodo) {
            if (in_array($coleta->recurso, ['pagamentos', 'recolhimentos'], true)) {
                foreach ($periodo['pagamentos'] as $pagamento) {
                    foreach ($pagamento['composicao'] as $item) {
                        $valores = $this->valores($item, ['principal', 'multa', 'juros', 'total']);
                        $detalhes = [
                            'darf' => $pagamento['numeroDARF'], 'tipo' => $pagamento['tipo'],
                            'sequencial' => $item['sequencial'], 'arrecadacao' => $periodo['dataArrecadacao'],
                            'vencimento' => $item['vencimento'], 'fornecedor' => $item['niFornecedor'] ?? null,
                            'adquirente' => $pagamento['niAdquirente'] ?? null,
                            'contribuinte' => $item['niContribuinte'] ?? $pagamento['niContribuinte'] ?? null,
                        ];
                        $quantidade += $this->salvar($coleta, [$pagamento['numeroDARF'], $item['sequencial']],
                            $this->competencia($item['pa']), $item['chaveDFE'] ?? null, $gerado, $detalhes, $valores);
                    }
                }

                continue;
            }

            foreach ($periodo[$coleta->recurso] as $registro) {
                $cbs = $registro['cbs'];
                if ($coleta->recurso === 'creditos') {
                    $apropriacao = $cbs['apropriacao'];
                    $uso = $apropriacao['utilizacao'];
                    $valores = $this->valores($cbs, ['apurado', 'excedente'])
                        + $this->valores($apropriacao, ['apropriado', 'aApropriar', 'suspenso', 'inapropriavel', 'prescrito'])
                        + $this->valores($uso, ['utilizado', 'restabelecido', 'inutilizavel'])
                        + $this->valores($uso['naoUtilizado'], ['saldoCredor', 'pedidoRessarcimento']);
                } else {
                    $valores = $this->valores($cbs, ['apurado', 'excedente', 'inexigivel', 'suspenso', 'pgtoAntecipado', 'extinto', 'saldoDevedor']);
                }
                $identidade = [$periodo['pa'], $registro['origem'], $registro['documento'], $registro['chave']];
                $detalhes = [
                    'origem' => $registro['origem'], 'documento' => $registro['documento'],
                    'emissao' => $registro['emissao'], 'registro' => $registro['registro'],
                ];
                $quantidade += $this->salvar($coleta, $identidade, $this->competencia($periodo['pa']), $registro['chave'],
                    $this->instante($registro['atualizacao']), $detalhes, $valores);
            }
        }

        return $quantidade;
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  array<string, array{string, string, ?string}>  $operacoes
     */
    private function ibs(object $coleta, array $dados, array &$operacoes): int
    {
        Validator::make($dados, [
            'header.operacoes' => 'required|array|list',
            'header.parametrosgeracao.qtdoperacoes' => 'required|integer|min:1',
        ])->validate();
        $header = $dados['header'];
        if (count($header['operacoes']) !== (int) $header['parametrosgeracao']['qtdoperacoes']) {
            throw ValidationException::withMessages(['arquivo' => 'Quantidade de operações IBS inconsistente.']);
        }
        $quantidade = 0;
        foreach ($header['operacoes'] as $operacao) {
            Validator::make(['op' => $operacao], [
                'op.ID' => 'required|digits_between:1,20', 'op.CHAVE_ACESSO' => ['required', 'string', 'regex:/^[0-9A-Z]{44,50}$/D'],
                'op.CNPJ_FORNECEDOR' => 'required|string|digits:8', 'op.CNPJ_ADQUIRENTE' => 'nullable|string|digits:8',
                'op.extrato_cc.lista' => 'required|array|list',
            ])->validate();
            $fornecedor = $operacao['CNPJ_FORNECEDOR'];
            $adquirente = $operacao['CNPJ_ADQUIRENTE'] ?? null;
            if (! in_array($coleta->raiz, [$adquirente, $fornecedor], true)) {
                throw ValidationException::withMessages(['arquivo' => 'Operação IBS de outra raiz de CNPJ.']);
            }
            $identificacao = [$operacao['CHAVE_ACESSO'], $fornecedor, $adquirente];
            if (isset($operacoes[$operacao['ID']]) && $operacoes[$operacao['ID']] !== $identificacao) {
                throw ValidationException::withMessages(['arquivo' => 'Partes da mesma operação IBS têm identificações diferentes.']);
            }
            $operacoes[$operacao['ID']] = $identificacao;
            foreach ($operacao['extrato_cc']['lista'] as $linha) {
                Validator::make(['item' => $linha], [
                    'item.ID' => 'required|digits_between:1,20', 'item.MOV' => 'required|string|max:255',
                    'item.DTH_LANCTO' => 'required|string',
                ])->validate();
                $valores = [];
                foreach ([
                    'CREDITO_A_PROPRIAR' => 'aApropriar', 'CREDITO_NAO_UTILIZADO' => 'saldoCredor',
                    'CREDITO_UTILIZADO' => 'utilizado', 'DEBITO_EM_ABERTO' => 'saldoDevedor',
                    'DEBITO_EXTINTO' => 'extinto', 'RECURSO_FINANCEIRO_A_TRANSFERIR' => 'aTransferir',
                    'RECURSO_FINANCEIRO_DISPONIVEL_PARA_TRANSFERENCIA' => 'disponivelTransferencia',
                ] as $campo => $nome) {
                    $valores[$nome] = $this->arquivo->dinheiro($linha[$campo] ?? null);
                }
                $detalhes = [
                    'operacao' => (string) $operacao['ID'], 'lancamento' => (string) $linha['ID'], 'movimento' => $linha['MOV'],
                    'fornecedor' => $fornecedor, 'adquirente' => $adquirente,
                ];
                $quantidade += $this->salvar($coleta, [$detalhes['operacao'], $detalhes['lancamento']],
                    substr($linha['DTH_LANCTO'], 0, 7), $operacao['CHAVE_ACESSO'], $this->instante($linha['DTH_LANCTO']), $detalhes, $valores);
            }
        }

        return $quantidade;
    }

    private function instante(string $valor): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d\d:\d\d:\d\d(?:\.\d{1,6})? ?(?:Z|[+-]\d\d:\d\d)$/D', $valor)) {
            throw ValidationException::withMessages(['arquivo' => 'Data de atualização ou lançamento com formato inválido.']);
        }
        try {
            $data = new DateTimeImmutable($valor);
            if (DateTimeImmutable::getLastErrors() !== false) {
                throw new \InvalidArgumentException;
            }

            return $data->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        } catch (\Exception) {
            throw ValidationException::withMessages(['arquivo' => 'Data de atualização ou lançamento inválida.']);
        }
    }

    /** @param array<string, mixed> $dados */
    private function iguais(string $json, array $dados): bool
    {
        $anterior = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        ksort($anterior);
        ksort($dados);

        return $anterior === $dados;
    }

    private function competencia(string $pa): string
    {
        return substr($pa, 3).'-'.substr($pa, 0, 2);
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  list<string>  $campos
     * @return array<string, string>
     */
    private function valores(array $dados, array $campos): array
    {
        $valores = [];
        foreach ($campos as $campo) {
            $valores[$campo] = $this->arquivo->dinheiro($dados[$campo] ?? 0);
        }

        return $valores;
    }

    /**
     * @param  list<int|string>  $identidade
     * @param  array<string, mixed>  $detalhes
     * @param  array<string, string>  $valores
     */
    private function salvar(object $coleta, array $identidade, string $competencia, ?string $chave, string $atualizacao, array $detalhes, array $valores): int
    {
        $escopo = [
            'cedente_id' => $coleta->cedente_id, 'raiz' => $coleta->raiz, 'ambiente' => $coleta->ambiente,
            'tributo' => $coleta->tributo, 'recurso' => $coleta->recurso,
        ];
        $id = hash('sha256', json_encode([$escopo, $identidade], JSON_THROW_ON_ERROR));
        $anterior = DB::table('tributo_registros')->where('identidade', $id)->first();
        if ($anterior) {
            if ($coleta->tributo === 'ibs' || $anterior->atualizacao === $atualizacao) {
                if ($anterior->atualizacao !== $atualizacao || $anterior->chave !== $chave
                    || $anterior->competencia !== $competencia
                    || ! $this->iguais($anterior->detalhes, $detalhes) || ! $this->iguais($anterior->valores, $valores)) {
                    throw ValidationException::withMessages(['arquivo' => 'O mesmo registro foi enviado com conteúdo divergente.']);
                }

                return 0;
            }
            if ($anterior->atualizacao > $atualizacao) {
                return 0;
            }
        }
        DB::table('tributo_registros')->updateOrInsert(['identidade' => $id], $escopo + [
            'coleta_id' => $coleta->id, 'chave' => $chave, 'competencia' => $competencia, 'atualizacao' => $atualizacao,
            'credito' => $coleta->recurso === 'creditos' || ($coleta->tributo === 'ibs' &&
                ($valores['aApropriar'] !== '0.00' || $valores['utilizado'] !== '0.00' || $valores['saldoCredor'] !== '0.00')),
            'debito' => $coleta->recurso === 'debitos' || ($coleta->tributo === 'ibs' &&
                ($valores['extinto'] !== '0.00' || $valores['saldoDevedor'] !== '0.00')),
            'detalhes' => json_encode($detalhes, JSON_THROW_ON_ERROR), 'valores' => json_encode($valores, JSON_THROW_ON_ERROR),
            'created_at' => $anterior->created_at ?? now(), 'updated_at' => now(),
        ]);

        return 1;
    }
}
