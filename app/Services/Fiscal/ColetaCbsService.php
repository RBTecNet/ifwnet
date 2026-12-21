<?php

namespace App\Services\Fiscal;

use App\Models\Cedente;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ColetaCbsService
{
    public function __construct(private readonly ReceitaCbsClient $receita, private readonly ImportarApuracaoService $importador) {}

    /** @param array{client_id: string, client_secret: string, ni_consumidor: string} $dados */
    public function configurar(Cedente $empresa, string $ambiente, array $dados): void
    {
        $filtro = ['cedente_id' => $empresa->id, 'ambiente' => $ambiente];
        $chave = hash('sha256', $dados['client_id']);
        $atual = DB::table('tributo_credenciais')->where($filtro)->first();
        if ($atual && $atual->identificador !== $chave) {
            abort_if(DB::table('tributo_coletas')->where($filtro)->whereIn('status', ['abrindo', 'pendente'])->exists(),
                409, 'Finalize as coletas antes de trocar o Client ID.');
        }
        DB::table('tributo_credenciais')->updateOrInsert($filtro, [
            'raiz' => substr($empresa->cnpj, 0, 8), 'identificador' => $chave,
            'credencial' => Crypt::encryptString(json_encode($dados, JSON_THROW_ON_ERROR)),
            'created_at' => $atual->created_at ?? now(), 'updated_at' => now(),
        ]);
    }

    private function credencial(int $empresa, string $raiz, string $ambiente): object
    {
        $registro = DB::table('tributo_credenciais')->where('cedente_id', $empresa)
            ->where('raiz', $raiz)->where('ambiente', $ambiente)->first();
        if (! $registro) {
            throw ValidationException::withMessages(['credenciais' => 'Configure as credenciais da Receita para esta empresa e ambiente.']);
        }

        return $registro;
    }

    /** @return array{empresa_id: int, cnpj_raiz: string, ambiente: string, configurada: bool, aberturas_restantes: array<string, int>|null} */
    public function status(Cedente $empresa, string $ambiente): array
    {
        $raiz = substr($empresa->cnpj, 0, 8);
        $id = DB::table('tributo_credenciais')->where('cedente_id', $empresa->id)
            ->where('raiz', $raiz)->where('ambiente', $ambiente)->value('identificador');

        return [
            'empresa_id' => $empresa->id,
            'cnpj_raiz' => $raiz,
            'ambiente' => $ambiente,
            'configurada' => $id !== null,
            'aberturas_restantes' => $id ? $this->cotas($id) : null,
        ];
    }

    /** @return array<string, int> */
    private function cotas(string $identificador): array
    {
        $inicioDia = now('America/Sao_Paulo')->startOfDay()->setTimezone(config('app.timezone'));
        $usadas = DB::table('tributo_coletas')->where('credencial_id', $identificador)
            ->where('created_at', '>=', $inicioDia)->groupBy('recurso')
            ->selectRaw('recurso, COUNT(*) as quantidade')->pluck('quantidade', 'recurso');
        $cotas = [];
        foreach (['creditos', 'debitos', 'pagamentos', 'recolhimentos'] as $recurso) {
            $cotas[$recurso] = max(0, 4 - ($usadas[$recurso] ?? 0));
        }

        return $cotas;
    }

    public function abrir(Cedente $empresa, string $ambiente, string $recurso): int
    {
        $raiz = substr($empresa->cnpj, 0, 8);
        $registro = $this->credencial($empresa->id, $raiz, $ambiente);
        $lock = Cache::lock("cbs-abertura-{$registro->identificador}-{$recurso}", 120);
        abort_unless($lock->get(), 409, 'Há outra abertura em andamento.');
        try {
            $mesmoEscopo = ['raiz' => $raiz, 'ambiente' => $ambiente, 'tributo' => 'cbs', 'recurso' => $recurso];
            abort_if(DB::table('tributo_coletas')->where($mesmoEscopo)->whereIn('status', ['abrindo', 'pendente'])->exists(),
                409, 'Já existe uma coleta ativa para a raiz e o recurso. Consulte as coletas.');
            abort_if($this->cotas($registro->identificador)[$recurso] === 0, 429,
                'Limite diário de quatro solicitações por credencial e recurso atingido.');

            $dados = json_decode(Crypt::decryptString($registro->credencial), true, 8, JSON_THROW_ON_ERROR);
            try {
                $token = $this->receita->token($dados);
            } catch (Throwable) {
                abort(502, 'A Receita não forneceu o token. Confira a credencial e a disponibilidade do serviço.');
            }
            $id = DB::table('tributo_coletas')->insertGetId($mesmoEscopo + [
                'cedente_id' => $empresa->id, 'fonte' => 'receita', 'credencial_id' => $registro->identificador,
                'status' => 'abrindo', 'created_at' => now(), 'updated_at' => now(),
            ]);
            try {
                $resposta = $this->receita->abrir($ambiente, $recurso, $raiz, $token);
                $tiquete = $resposta->json('tiqueteSolicitacao');
            } catch (Throwable) {
                $this->estado($id, 'incerta', 'Sem confirmação da abertura. Verifique a Receita antes de repetir.');
                abort(504, "Abertura sem confirmação. Consulte a coleta {$id}.");
            }
            if ($resposta->status() !== 201 || ! is_string($tiquete) || ! preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $tiquete)) {
                $this->estado($id, $resposta->clientError() ? 'erro' : 'incerta', 'Abertura sem tíquete válido. HTTP '.$resposta->status());
                abort($resposta->status() === 429 ? 429 : 502, "A Receita não confirmou a abertura. Consulte a coleta {$id}.");
            }
            $espera = (int) $resposta->json('tEASegundos', 120);
            DB::table('tributo_coletas')->where('id', $id)->update([
                'tiquete' => $tiquete, 'status' => 'pendente', 'updated_at' => now(),
                'proxima_consulta' => now()->addSeconds(max(60, min(900, $espera))),
            ]);

            return $id;
        } finally {
            $lock->release();
        }
    }

    public function atualizar(int $id): void
    {
        $lock = Cache::lock('cbs-consulta-'.$id, 600);
        if (! $lock->get()) {
            return;
        }
        $coleta = null;
        try {
            $coleta = DB::table('tributo_coletas')->where('id', $id)->first();
            if (! $coleta || $coleta->fonte !== 'receita' || ! $coleta->tiquete
                || ! in_array($coleta->status, ['pendente', 'falha_download'], true)) {
                return;
            }
            $registro = $this->credencial($coleta->cedente_id, $coleta->raiz, $coleta->ambiente);
            if ($registro->identificador !== $coleta->credencial_id) {
                $this->estado($id, 'erro', 'A credencial foi substituída.');

                return;
            }
            $dados = json_decode(Crypt::decryptString($registro->credencial), true, 8, JSON_THROW_ON_ERROR);
            $token = $this->receita->token($dados);
            $situacao = $this->receita->situacao($coleta, $token);
            if (in_array($situacao, ['ERRO', 'EXPIRADA'], true)) {
                $this->estado($id, strtolower($situacao), 'Situação na Receita: '.$situacao);

                return;
            }
            if ($situacao !== 'CONCLUIDA') {
                $this->reagendar($coleta, null, 2);

                return;
            }
            $json = $this->receita->baixar($coleta, $token);
            $this->importador->importar($id, [$json], $json, $dados['ni_consumidor']);
        } catch (ValidationException $erro) {
            $this->estado($id, 'falha_download', $erro->errors()['download'][0]
                ?? 'Confira credenciais, tíquete, CNPJ, consumidor e leiaute do arquivo.');
        } catch (Throwable $erro) {
            if ($coleta === null) {
                throw $erro;
            }
            $this->reagendar($coleta, 'Falha na consulta ou no download. Confira a credencial, a disponibilidade e o host autorizado.', 5);
        } finally {
            $lock->release();
        }
    }

    private function reagendar(object $coleta, ?string $motivo, int $minutos): void
    {
        if (now()->subHours(4)->greaterThanOrEqualTo($coleta->created_at)) {
            $this->estado($coleta->id, 'falha_download', $motivo ?? 'Processamento ainda sem confirmação após quatro horas.');

            return;
        }
        $this->estado($coleta->id, 'pendente', $motivo, $minutos);
    }

    private function estado(int $id, string $status, ?string $mensagem, ?int $minutos = null): void
    {
        DB::table('tributo_coletas')->where('id', $id)->update([
            'status' => $status, 'erro' => $mensagem, 'updated_at' => now(),
            'proxima_consulta' => $minutos ? now()->addMinutes($minutos) : null,
        ]);
    }
}
