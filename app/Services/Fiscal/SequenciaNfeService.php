<?php

namespace App\Services\Fiscal;

use App\Enums\Fiscal\AmbienteNfe;
use App\Models\Nfe;
use App\Models\NfeInutilizacao;
use App\NotaFiscal\Exceptions\NumeracaoNaoPodeRetrocederException;
use Illuminate\Support\Facades\DB;

/**
 * Entrega o proximo numero de nota de um cedente.
 *
 * Mesmo padrao do numerador da NFS-e: SELECT ... FOR UPDATE dentro de transacao. Sem o lock,
 * dois workers transmitindo ao mesmo tempo pegariam o mesmo numero e a SEFAZ recusaria a segunda
 * nota como duplicada.
 *
 * O numero so e consumido na hora de transmitir. Rascunho nao queima numeracao, e nota rejeitada
 * mantem o numero que ja tinha para ser corrigida e reenviada — furo na sequencia so se resolve
 * com inutilizacao, entao numero e recurso escasso.
 */
class SequenciaNfeService
{
    public function proximoNumero(int $cedenteId, int $serie, AmbienteNfe $ambiente, int $modelo = 55): int
    {
        return DB::transaction(function () use ($cedenteId, $serie, $modelo, $ambiente): int {
            $sequencia = DB::table('nfe_numeracoes')
                ->where('cedente_id', $cedenteId)
                ->where('modelo', $modelo)
                ->where('serie', $serie)
                ->where('ambiente', $ambiente->value)
                ->lockForUpdate()
                ->first();

            if ($sequencia === null) {
                DB::table('nfe_numeracoes')->insert([
                    'tenant_id' => $this->tenantDoCedente($cedenteId),
                    'cedente_id' => $cedenteId,
                    'modelo' => $modelo,
                    'serie' => $serie,
                    'ambiente' => $ambiente->value,
                    'proximo_numero' => 2,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return 1;
            }

            $numero = (int) $sequencia->proximo_numero;
            if ($numero > 999999999) {
                throw new \InvalidArgumentException('Numeração NF-e esgotada.');
            }

            DB::table('nfe_numeracoes')
                ->where('id', $sequencia->id)
                ->update([
                    'proximo_numero' => $numero + 1,
                    'updated_at' => now(),
                ]);

            return $numero;
        });
    }

    /**
     * Numero que sera usado na proxima nota, sem consumi-lo. Serve so para exibir na tela.
     */
    public function espiarProximoNumero(int $cedenteId, int $serie, AmbienteNfe $ambiente, int $modelo = 55): int
    {
        $proximo = DB::table('nfe_numeracoes')
            ->where('cedente_id', $cedenteId)
            ->where('modelo', $modelo)
            ->where('serie', $serie)
            ->where('ambiente', $ambiente->value)
            ->value('proximo_numero');

        return $proximo !== null ? (int) $proximo : 1;
    }

    /**
     * Continua a numeracao a partir da ultima nota que a empresa ja emitiu, mesmo que ela tenha
     * sido emitida em outro sistema.
     *
     * Quase nenhuma empresa comeca do 1: a numeracao da NF-e e continua e o fisco cobra
     * explicacao por numero que sumiu. Comecar do 1 quando ja existe uma nota 4.500 la fora
     * geraria 4.500 rejeicoes por duplicidade — ou, pior, notas com numero repetido.
     *
     * Nunca retrocede sobre numero que este sistema ja usou: isso reemitiria numeros existentes.
     *
     * @throws NumeracaoNaoPodeRetrocederException
     */
    public function definirUltimaNotaEmitida(
        int $cedenteId,
        int $serie,
        AmbienteNfe $ambiente,
        int $ultimaNotaEmitida,
        int $modelo = 55,
    ): void {
        $proximo = max(1, $ultimaNotaEmitida + 1);

        $maiorJaUsado = (int) Nfe::query()
            ->where('cedente_id', $cedenteId)
            ->where('modelo', $modelo)
            ->where('serie', $serie)
            ->where('ambiente', $ambiente->value)
            ->max('numero');

        if ($maiorJaUsado > 0 && $proximo <= $maiorJaUsado) {
            throw new NumeracaoNaoPodeRetrocederException(
                "Esta empresa já emitiu por aqui a nota {$maiorJaUsado}. A numeração não pode voltar para trás — "
                ."o número mínimo que você pode informar é {$maiorJaUsado}.",
            );
        }

        DB::transaction(function () use ($cedenteId, $serie, $modelo, $ambiente, $proximo): void {
            $sequencia = DB::table('nfe_numeracoes')
                ->where('cedente_id', $cedenteId)
                ->where('modelo', $modelo)
                ->where('serie', $serie)
                ->where('ambiente', $ambiente->value)
                ->lockForUpdate()
                ->first();

            if ($sequencia === null) {
                DB::table('nfe_numeracoes')->insert([
                    'tenant_id' => $this->tenantDoCedente($cedenteId),
                    'cedente_id' => $cedenteId,
                    'modelo' => $modelo,
                    'serie' => $serie,
                    'ambiente' => $ambiente->value,
                    'proximo_numero' => $proximo,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return;
            }

            if ($proximo < (int) $sequencia->proximo_numero) {
                throw new \InvalidArgumentException('A sequência não pode retroceder.');
            }
            DB::table('nfe_numeracoes')
                ->where('id', $sequencia->id)
                ->update(['proximo_numero' => $proximo, 'updated_at' => now()]);
        });
    }

    /**
     * Numeros que foram reservados mas nunca viraram nota valida — os "buracos" da sequencia.
     *
     * A Receita cobra explicacao por numero que sumiu, e a unica forma de explicar e inutilizar.
     * Só entram aqui os numeros que NAO tem nota nenhuma: numero de nota recusada continua sendo
     * dela, para ser corrigida e reenviada.
     *
     * @return array<int, int>
     */
    public function buracosNaSequencia(int $cedenteId, int $serie, AmbienteNfe $ambiente, int $modelo = 55): array
    {
        $proximo = $this->espiarProximoNumero($cedenteId, $serie, $ambiente, $modelo);

        if ($proximo <= 1) {
            return [];
        }

        $usados = Nfe::query()
            ->withTrashed()
            ->where('cedente_id', $cedenteId)
            ->where('modelo', $modelo)
            ->where('serie', $serie)
            ->where('ambiente', $ambiente->value)
            ->whereNotNull('numero')
            ->whereNull('deleted_at')
            ->pluck('numero')
            ->map(fn ($numero) => (int) $numero)
            ->all();

        $primeiro = (int) Nfe::query()
            ->where('cedente_id', $cedenteId)
            ->where('modelo', $modelo)
            ->where('serie', $serie)
            ->where('ambiente', $ambiente->value)
            ->min('numero');

        /** Sem nenhuma nota emitida, não há sequência da qual falar. */
        if ($primeiro === 0) {
            return [];
        }

        $inutilizados = $this->numerosJaInutilizados($cedenteId, $serie, $ambiente, $modelo);

        $buracos = [];

        for ($numero = $primeiro; $numero < $proximo; $numero++) {
            if (! in_array($numero, $usados, true) && ! in_array($numero, $inutilizados, true)) {
                $buracos[] = $numero;
            }
        }

        return $buracos;
    }

    /**
     * @return array<int, int>
     */
    private function numerosJaInutilizados(int $cedenteId, int $serie, AmbienteNfe $ambiente, int $modelo = 55): array
    {
        $numeros = [];

        $faixas = NfeInutilizacao::query()
            ->where('cedente_id', $cedenteId)
            ->where('modelo', $modelo)
            ->where('serie', $serie)
            ->where('ambiente', $ambiente->value)
            ->where('status', NfeInutilizacao::STATUS_REGISTRADA)
            ->get(['numero_inicial', 'numero_final']);

        foreach ($faixas as $faixa) {
            for ($numero = $faixa->numero_inicial; $numero <= $faixa->numero_final; $numero++) {
                $numeros[] = $numero;
            }
        }

        return $numeros;
    }

    /**
     * tenant do cedente dono da sequencia. Vem do proprio cedente, e nao do contexto:
     * a sequencia pertence a empresa, e a emissao roda tambem em fila e console.
     * Sem isto a linha nasce orfa e some de qualquer consulta feita pelo model.
     */
    private function tenantDoCedente(int $cedenteId): ?int
    {
        $tenantId = DB::table('cedentes')->where('id', $cedenteId)->value('tenant_id');

        return $tenantId !== null ? (int) $tenantId : null;
    }
}
