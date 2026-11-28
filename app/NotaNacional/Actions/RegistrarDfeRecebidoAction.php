<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\NfseRecebida;
use App\Models\NfseRecebidaEvento;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\NfseRecebidaXmlParser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ingestão de um item do lote de distribuição de DFe (NSU) em `nfse_recebidas` /
 * `nfse_recebida_eventos`, com cálculo de direção (D4) e situação (D5).
 *
 * Idempotente: reprocessar um NSU já gravado é no-op silencioso (unique cedente_id+nsu).
 * Nunca lança exceção por item malformado — loga e segue, para não travar o cursor.
 */
class RegistrarDfeRecebidoAction
{
    /**
     * Efeito de cada TipoEvento do envelope sobre `nfse_recebidas.situacao` (D5).
     * Ausência de chave = evento não altera a situação.
     *
     * @var array<string, string>
     */
    private const EFEITO_SITUACAO = [
        'CANCELAMENTO' => NfseRecebida::SITUACAO_CANCELADA,
        'CANCELAMENTO_DEFERIDO_ANALISE_FISCAL' => NfseRecebida::SITUACAO_CANCELADA,
        'CANCELAMENTO_POR_OFICIO' => NfseRecebida::SITUACAO_CANCELADA,
        'CANCELAMENTO_POR_SUBSTITUICAO' => NfseRecebida::SITUACAO_SUBSTITUIDA,
        'BLOQUEIO_POR_OFICIO' => NfseRecebida::SITUACAO_BLOQUEADA,
        'DESBLOQUEIO_POR_OFICIO' => NfseRecebida::SITUACAO_NORMAL,
        'CANCELAMENTO_INDEFERIDO_ANALISE_FISCAL' => NfseRecebida::SITUACAO_NORMAL,
        'ANULACAO_REJEICAO' => NfseRecebida::SITUACAO_NORMAL,
    ];

    public function __construct(
        private readonly NfseRecebidaXmlParser $parser,
    ) {}

    /**
     * @param  array<string, mixed>  $itemDistribuicao
     */
    public function execute(Cedente $cedente, array $itemDistribuicao): void
    {
        $nsu = (int) $this->valor($itemDistribuicao, 'NSU');
        $tipoDocumento = strtoupper((string) $this->valor($itemDistribuicao, 'TipoDocumento'));

        DB::table('dfe_inbox')->updateOrInsert(['cedente_id' => $cedente->id, 'tipo' => 'nfse', 'ambiente' => AmbienteNfse::paraCedente($cedente), 'nsu' => $nsu], ['conteudo' => encrypt(json_encode($itemDistribuicao, JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
        try {
            $xml = $this->descompactarXml($this->valor($itemDistribuicao, 'ArquivoXml'));

            if ($xml === null) {
                throw new \RuntimeException('Documento NSU inválido; cursor preservado.');
            }

            match ($tipoDocumento) {
                'NFSE' => $this->registrarNota($cedente, $nsu, $xml, $itemDistribuicao),
                'EVENTO' => $this->registrarEvento($cedente, $nsu, $xml, $itemDistribuicao),
                default => null, // DPS, PEDIDO_REGISTRO_EVENTO, CNC, NENHUM: apenas avançam o cursor
            };
        } catch (Throwable $throwable) {
            Log::warning('Falha ao registrar item de distribuição de DFe recebido (item ignorado).', [
                'cedente_id' => $cedente->id,
                'nsu' => $nsu,
                'tipo_documento' => $tipoDocumento,
                'erro_tipo' => get_class($throwable),
            ]);
            throw $throwable;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function registrarNota(Cedente $cedente, int $nsu, string $xml, array $item): void
    {
        $dados = $this->parser->parseNfse($xml);

        $prestador = preg_replace('/\D/', '', (string) $dados['prestador_documento']) ?? '';
        $cnpjCedente = preg_replace('/\D/', '', (string) $cedente->cnpj) ?? '';
        $direcao = $prestador !== '' && $prestador === $cnpjCedente
            ? NfseRecebida::DIRECAO_EMITIDA
            : NfseRecebida::DIRECAO_TOMADA;

        $chave = $dados['chave_acesso'] ?? '';

        if ($chave === '') {
            Log::warning('NFS-e recebida sem chave de acesso; item ignorado.', [
                'cedente_id' => $cedente->id,
                'nsu' => $nsu,
            ]);

            return;
        }

        $nota = NfseRecebida::updateOrCreate(
            ['cedente_id' => $cedente->id, 'chave_acesso' => $chave],
            [
                'nsu' => $nsu,
                'direcao' => $direcao,
                'numero_nfse' => $dados['numero_nfse'],
                'serie_nfse' => $dados['serie_nfse'],
                'codigo_verificacao' => $dados['codigo_verificacao'],
                'data_emissao' => $this->data($dados['data_emissao']),
                'data_geracao_nsu' => $this->data($this->valor($item, 'DataHoraGeracao')),
                'prestador_documento' => $prestador,
                'prestador_nome' => $dados['prestador_nome'],
                'tomador_documento' => $this->soDigitos($dados['tomador_documento']),
                'tomador_nome' => $dados['tomador_nome'],
                'valor_servico' => $dados['valor_servico'],
                'valor_iss' => $dados['valor_iss'],
                'valor_liquido' => $dados['valor_liquido'],
                'xml' => $xml,
            ],
        );

        // Cobre o caso de o evento ter chegado antes da nota.
        $this->recalcularSituacao($cedente, $chave, $nota);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function registrarEvento(Cedente $cedente, int $nsu, string $xml, array $item): void
    {
        $dados = $this->parser->parseEvento($xml);
        $chave = $dados['chave_acesso'] ?? '';

        NfseRecebidaEvento::firstOrCreate(
            ['cedente_id' => $cedente->id, 'nsu' => $nsu],
            [
                'chave_acesso' => $chave,
                'tipo_evento' => strtoupper((string) $this->valor($item, 'TipoEvento')),
                'codigo_evento' => $dados['codigo_evento'],
                'sequencia' => $dados['sequencia'] !== null ? (int) $dados['sequencia'] : null,
                'data_evento' => $this->data($dados['data_evento']),
                'motivo' => $dados['motivo'],
                'xml' => $xml,
            ],
        );

        if ($chave !== '') {
            $this->recalcularSituacao($cedente, $chave);
        }
    }

    /**
     * Recalcula a situação corrente da nota olhando TODOS os eventos da chave em ordem
     * (data_evento, depois sequencia) e aplicando o último efeito não-nulo. Idempotente:
     * a ordem de chegada dos eventos não importa (D5).
     */
    private function recalcularSituacao(Cedente $cedente, string $chave, ?NfseRecebida $nota = null): void
    {
        $nota ??= NfseRecebida::query()
            ->where('cedente_id', $cedente->id)
            ->where('chave_acesso', $chave)
            ->first();

        if ($nota === null) {
            return;
        }

        $eventos = NfseRecebidaEvento::query()
            ->where('cedente_id', $cedente->id)
            ->where('chave_acesso', $chave)
            ->orderBy('data_evento')
            ->orderBy('sequencia')
            ->get();

        $situacao = NfseRecebida::SITUACAO_NORMAL;

        foreach ($eventos as $evento) {
            $efeito = self::EFEITO_SITUACAO[$evento->tipo_evento] ?? null;

            if ($efeito !== null) {
                $situacao = $efeito;
            }
        }

        if ($nota->situacao !== $situacao) {
            $nota->update(['situacao' => $situacao]);
        }
    }

    private function descompactarXml(mixed $arquivoXml): ?string
    {
        if (! is_string($arquivoXml) || trim($arquivoXml) === '') {
            return null;
        }

        // Já pode vir como XML puro (fakes/testes) — detecta e passa direto.
        if (str_starts_with(ltrim($arquivoXml), '<')) {
            return $arquivoXml;
        }

        $decoded = base64_decode($arquivoXml, true);

        if ($decoded === false) {
            return null;
        }

        $xml = @gzdecode($decoded);

        return $xml === false ? null : $xml;
    }

    /**
     * Leitura tolerante a caixa das chaves do envelope do ADN (PascalCase/camelCase).
     *
     * @param  array<string, mixed>  $item
     */
    private function valor(array $item, string $chave): mixed
    {
        if (array_key_exists($chave, $item)) {
            return $item[$chave];
        }

        $alvo = strtolower($chave);

        foreach ($item as $k => $v) {
            if (is_string($k) && strtolower($k) === $alvo) {
                return $v;
            }
        }

        return null;
    }

    private function soDigitos(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $valor) ?? '';

        return $digitos === '' ? null : $digitos;
    }

    private function data(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($valor));
        } catch (Throwable) {
            return null;
        }
    }
}
