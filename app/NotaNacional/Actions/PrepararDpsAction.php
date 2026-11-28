<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Fiscal;
use App\NotaNacional\DTO\DpsData;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Tabelas\TabelasFiscaisNfse;
use Illuminate\Support\Carbon;
use RuntimeException;

class PrepararDpsAction
{
    /**
     * @param  array<string, mixed>  $contexto
     * @return array<string, mixed>
     */
    public function execute(Cedente $cedente, DpsData $dados, array $contexto = []): array
    {
        $cedente->loadMissing('fiscal');

        $numeroDps = $this->requiredString($contexto, 'numero_dps');
        $serieDps = $this->requiredString($contexto, 'serie_dps');
        $competencia = $this->requiredString($contexto, 'competencia');
        $codigoMunicipioEmitente = $this->stringOrFallback(
            $contexto,
            'codigo_municipio_emitente',
            $dados->servico->codigoMunicipioPrestacao,
        );
        $dataEmissao = $this->stringOrFallback(
            $contexto,
            'data_emissao',
            now()->toIso8601String(),
        );
        $versaoAplicacao = $this->stringOrFallback(
            $contexto,
            'versao_aplicacao',
            '1.0',
        );

        $blocoTributario = $this->resolverBlocoTributario($cedente, $cedente->fiscal);
        $prestadorDocumento = $this->somenteNumeros($cedente->cnpj ?: (string) data_get($dados->prestador, 'documento'));
        $tipoInscricao = $this->tipoInscricao($prestadorDocumento);
        $leiaute = config('nfse_nacional.leiautes.'.AmbienteNfse::paraCedente($cedente));
        if (! in_array($leiaute, ['nt009', 'nt009_20261124', 'v1.01'], true)) {
            throw new RuntimeException('Leiaute da NFS-e não configurado para este ambiente.');
        }
        $nt009 = in_array($leiaute, ['nt009', 'nt009_20261124'], true);
        $destinatarioNaRaiz = $leiaute === 'nt009_20261124';

        return [
            'DPS' => [
                'versao' => (string) config('nfse_nacional.versao_schema', '1.01'),
                'infDPS' => [
                    'Id' => $this->gerarIdDps(
                        cLocEmi: $codigoMunicipioEmitente,
                        tpInscr: $tipoInscricao,
                        inscricao: $prestadorDocumento,
                        serie: $serieDps,
                        numeroDps: $numeroDps,
                    ),
                    'tpAmb' => AmbienteNfse::tpAmb($cedente),
                    'dhEmi' => Carbon::parse($dataEmissao)->toIso8601String(),
                    'verAplic' => $versaoAplicacao,
                    'serie' => $serieDps,
                    'nDPS' => $numeroDps,
                    'dCompet' => Carbon::parse($competencia)->toDateString(),
                    'tpEmit' => 1,
                    ...($nt009 ? ['finNFSe' => $dados->ibsCbs?->finalidade ?? '0'] : []),
                    'cLocEmi' => $codigoMunicipioEmitente,
                    'subst' => $this->substituicao($contexto),
                    'prest' => [
                        $tipoInscricao === '2' ? 'CNPJ' : 'CPF' => $prestadorDocumento,
                        'IM' => $this->somenteNumeros($cedente->im) ?: null,
                        'regTrib' => $blocoTributario['regTrib'],
                    ],
                    'toma' => $this->montarTomador($dados),
                    // Pacote oficial de 24/11: obrigatório mesmo sem o grupo IBS/CBS.
                    ...($destinatarioNaRaiz ? ['indDest' => $dados->ibsCbs?->indicadorDestinatario ?? '0'] : []),
                    'serv' => [
                        'locPrest' => [
                            'cLocPrestacao' => $dados->servico->codigoMunicipioPrestacao,
                        ],
                        'cServ' => [
                            'cTribNac' => $dados->servico->codigoTributacaoNacional,
                            'cTribMun' => $dados->servico->codigoTributacaoMunicipal,
                            ...($nt009 ? ['cNBS' => $dados->servico->codigoNbs] : []),
                            'xDescServ' => $dados->servico->descricao,
                            ...($nt009 ? [] : ['cNBS' => $dados->servico->codigoNbs]),
                        ],
                    ],
                    'valores' => [
                        'vServPrest' => [
                            'vServ' => $this->formatDecimal($dados->valores->valorServico),
                        ],
                        'trib' => [
                            'tribMun' => [
                                'tribISSQN' => 1,
                                'tpRetISSQN' => $dados->valores->issRetido ? 2 : 1,
                            ],
                            'totTrib' => $blocoTributario['totTrib'],
                        ],
                    ],
                    'IBSCBS' => $this->grupoIbsCbs($dados, $nt009, $destinatarioNaRaiz),
                ],
            ],
            'meta' => [
                'regime_tributario' => $blocoTributario['regime'],
            ],
        ];
    }

    /**
     * Grupo IBS/CBS da DPS, na ordem exigida pela sequence do XSD:
     * finNFSe → indFinal → cIndOp → tpOper → gRefNFSe → tpEnteGov → indDest → dest →
     * imovel → valores. Fora de ordem o esquema rejeita, mesmo com o conteúdo certo.
     *
     * Só os campos do caso comum entram aqui — prestação de serviço regular em que o
     * tomador é o próprio destinatário. `dest` fica de fora de propósito: informá-lo com
     * indDest = 0 é rejeição (E0910). No pacote de homologação de 24/11/2026,
     * indDest/dest ficam em infDPS, depois de toma, e não dentro deste grupo.
     *
     * @return array<string, mixed>|null
     */
    private function grupoIbsCbs(DpsData $dados, bool $nt009, bool $destinatarioNaRaiz): ?array
    {
        $ibsCbs = $dados->ibsCbs;

        if ($ibsCbs === null) {
            return null;
        }

        if ($nt009) {
            $exigeTributacao = TabelasFiscaisNfse::exigeTributacaoIbsCbs($ibsCbs->situacaoTributaria);

            return [
                'cIndOp' => $exigeTributacao ? $ibsCbs->indicadorOperacao : null,
                ...($destinatarioNaRaiz ? [] : ['indDest' => $ibsCbs->indicadorDestinatario]),
                'valores' => [
                    'trib' => [
                        'CST' => $ibsCbs->situacaoTributaria,
                        'cClassTrib' => $ibsCbs->classificacaoTributaria,
                        'gIBSCBS' => $exigeTributacao ? '' : null,
                    ],
                ],
            ];
        }

        return [
            'finNFSe' => $ibsCbs->finalidade,
            'cIndOp' => $ibsCbs->indicadorOperacao,
            'indDest' => $ibsCbs->indicadorDestinatario,
            'valores' => [
                'trib' => [
                    'gIBSCBS' => [
                        'CST' => $ibsCbs->situacaoTributaria,
                        'cClassTrib' => $ibsCbs->classificacaoTributaria,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $contexto
     * @return array<string, string>|null
     */
    private function substituicao(array $contexto): ?array
    {
        $substituicao = $contexto['substituicao'] ?? null;

        if (! is_array($substituicao)) {
            return null;
        }

        $chave = trim((string) ($substituicao['chave'] ?? ''));
        $codigo = trim((string) ($substituicao['codigo_motivo'] ?? ''));
        $motivo = trim((string) ($substituicao['motivo'] ?? ''));

        if ($chave === '' || ! in_array($codigo, ['01', '02', '03', '04', '05', '99'], true) || mb_strlen($motivo) < 15 || mb_strlen($motivo) > 255) {
            throw new RuntimeException('Dados de substituição da NFS-e inválidos.');
        }

        return [
            'chSubstda' => $chave,
            'cMotivo' => $codigo,
            'xMotivo' => $motivo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function montarTomador(DpsData $dados): array
    {
        $documento = $this->somenteNumeros($dados->tomador->documento);
        $tipoDocumento = strlen($documento) === 14 ? 'CNPJ' : 'CPF';

        $tomador = [
            $tipoDocumento => $documento,
            'xNome' => $dados->tomador->nome,
        ];

        if (filled($dados->tomador->logradouro)) {
            $logradouro = $this->campoEnderecoObrigatorio($dados->tomador->logradouro, 'logradouro', 255);
            $numero = $this->numeroEndereco($dados->tomador->numero);
            $bairro = $this->campoEnderecoObrigatorio($dados->tomador->bairro, 'bairro', 60);
            $codigoMunicipio = $this->somenteNumeros((string) $dados->tomador->codigoMunicipio);
            $cep = $this->somenteNumeros((string) $dados->tomador->cep);

            if (strlen($codigoMunicipio) !== 7 || strlen($cep) !== 8) {
                throw new RuntimeException('Endereço do tomador possui município IBGE ou CEP inválido para a NFS-e.');
            }

            $tomador['end'] = [
                'endNac' => [
                    'cMun' => $codigoMunicipio,
                    'CEP' => $cep,
                ],
                'xLgr' => $logradouro,
                'nro' => $numero,
                'xCpl' => $this->campoEnderecoOpcional($dados->tomador->complemento, 156),
                'xBairro' => $bairro,
            ];
        }

        return $tomador;
    }

    private function campoEnderecoObrigatorio(?string $valor, string $campo, int $tamanhoMaximo): string
    {
        $valor = trim((string) $valor);

        if ($valor === '' || mb_strlen($valor) > $tamanhoMaximo) {
            throw new RuntimeException(sprintf('Endereço do tomador possui %s inválido para a NFS-e.', $campo));
        }

        return $valor;
    }

    private function campoEnderecoOpcional(?string $valor, int $tamanhoMaximo): ?string
    {
        $valor = trim((string) $valor);

        return $valor !== '' && mb_strlen($valor) <= $tamanhoMaximo ? $valor : null;
    }

    private function numeroEndereco(?string $numero): string
    {
        $numero = strtoupper(trim((string) $numero));

        if (ctype_digit($numero) || in_array($numero, ['S/N', 'SN'], true)) {
            return $numero === 'SN' ? 'S/N' : $numero;
        }

        throw new RuntimeException('Endereço do tomador possui número inválido para a NFS-e.');
    }

    /**
     * @return array{regime: string, regTrib: array<string, string>, totTrib: array<string, int|string>}
     */
    private function resolverBlocoTributario(Cedente $cedente, ?Fiscal $fiscal): array
    {
        $opSimpNac = trim((string) $fiscal?->opSimpNac);

        if ($opSimpNac === '') {
            $opSimpNac = $this->opcaoSimplesNacionalDoCedente($cedente);
        }

        // XSD sequence: opSimpNac → regApTribSN (opcional) → regEspTrib
        $regTrib = ['opSimpNac' => $opSimpNac];

        if ($opSimpNac === '3' && trim((string) $fiscal?->regApTribSN) !== '') {
            $regTrib['regApTribSN'] = trim((string) $fiscal?->regApTribSN);
        }

        $regTrib['regEspTrib'] = trim((string) ($fiscal?->regEspTrib ?: '0'));

        // Se for Não Optante (Lucro Presumido ou Real)
        if ($opSimpNac === '1') {
            return [
                'regime' => $this->regimeNaoOptante($cedente),
                'regTrib' => $regTrib,
                'totTrib' => [
                    'indTotTrib' => 0,
                ],
            ];
        }

        return [
            'regime' => $opSimpNac === '2' ? 'mei' : 'simples_nacional',
            'regTrib' => $regTrib,
            'totTrib' => [
                'pTotTribSN' => '0.00',
            ],
        ];
    }

    private function regimeNaoOptante(Cedente $cedente): string
    {
        return match ((int) $cedente->regime_tributario) {
            2 => 'lucro_presumido',
            3 => 'lucro_real',
            default => 'nao_optante',
        };
    }

    private function opcaoSimplesNacionalDoCedente(Cedente $cedente): string
    {
        return match ((int) $cedente->regime_tributario) {
            1 => '3',
            default => '1',
        };
    }

    /**
     * @return array{regime: string, regTrib: array<string, string>, totTrib: array<string, int|string>}
     */
    private function resolverPadrao(?Fiscal $fiscal): array
    {
        return [
            'regime' => 'outro',
            'regTrib' => [
                'opSimpNac' => trim((string) ($fiscal?->opSimpNac ?: '1')),
                'regEspTrib' => trim((string) ($fiscal?->regEspTrib ?: '0')),
            ],
            'totTrib' => [
                'indTotTrib' => 0,
            ],
        ];
    }

    private function gerarIdDps(string $cLocEmi, string $tpInscr, string $inscricao, string $serie, string $numeroDps): string
    {
        $codigoMunicipio = str_pad($this->somenteNumeros($cLocEmi), 7, '0', STR_PAD_LEFT);
        $inscricaoNormalizada = str_pad($this->somenteNumeros($inscricao), 14, '0', STR_PAD_LEFT);
        $serieNormalizada = str_pad($this->somenteNumeros($serie), 5, '0', STR_PAD_LEFT);
        $numeroNormalizado = str_pad($this->somenteNumeros($numeroDps), 15, '0', STR_PAD_LEFT);

        $numeric = $codigoMunicipio.$tpInscr.$inscricaoNormalizada.$serieNormalizada.$numeroNormalizado;

        if (strlen($numeric) !== 42) {
            throw new RuntimeException(sprintf('Id numérico da DPS deve ter 42 dígitos. Gerado: %d', strlen($numeric)));
        }

        return 'DPS'.$numeric;
    }

    private function tipoInscricao(string $documento): string
    {
        return strlen($documento) === 14 ? '2' : '1';
    }

    private function somenteNumeros(?string $valor): string
    {
        return preg_replace('/\D+/', '', (string) $valor) ?: '';
    }

    /**
     * @param  array<string, mixed>  $contexto
     */
    private function requiredString(array $contexto, string $key): string
    {
        $valor = trim((string) ($contexto[$key] ?? ''));

        if ($valor === '') {
            throw new RuntimeException(sprintf('Contexto obrigatório ausente para preparar a DPS: %s', $key));
        }

        return $valor;
    }

    /**
     * @param  array<string, mixed>  $contexto
     */
    private function stringOrFallback(array $contexto, string $key, string $fallback): string
    {
        $valor = trim((string) ($contexto[$key] ?? ''));

        return $valor !== '' ? $valor : $fallback;
    }

    private function formatDecimal(float $valor): string
    {
        return number_format($valor, 2, '.', '');
    }
}
