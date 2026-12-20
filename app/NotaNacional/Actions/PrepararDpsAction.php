<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\Fiscal;
use App\NotaNacional\DTO\DpsData;
use App\NotaNacional\DTO\TomadorData;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\LeiauteDps;
use App\NotaNacional\Tabelas\TabelasFiscaisNfse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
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
        $prestadorDocumento = preg_replace('/[^0-9A-Z]/', '', strtoupper($cedente->cnpj ?: (string) data_get($dados->prestador, 'documento')));
        $tipoInscricao = $this->tipoInscricao($prestadorDocumento);
        $versao = $contexto['versao'] ?? config('nfse_nacional.versoes_padrao.'.AmbienteNfse::paraCedente($cedente));
        $leiaute = new LeiauteDps($versao);
        $nt009 = $versao === '1.02';
        $codigo = $dados->servico->codigoTributacaoNacional;
        $semIss = str_starts_with($codigo, '99');
        $grupos = $dados->grupos;
        $destinatario = $dados->destinatario ? $this->montarParticipante($dados->destinatario) : null;
        $indicadorDestinatario = $destinatario !== null ? '1' : '0';
        $this->validarOperacao($dados, $nt009, $competencia);
        $tributos = $leiaute->grupo('TCTribTotal', $grupos['totTrib'] ?? null, 'tributos_aproximados') ?? $blocoTributario['totTrib'];
        if ($nt009) {
            $this->validarRegime($blocoTributario['regTrib'], $tributos);
        }

        return [
            'DPS' => [
                'versao' => $versao,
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
                        'IM' => LeiauteDps::especial($codigo) ? null : ($this->somenteNumeros($cedente->im) ?: null),
                        'regTrib' => $blocoTributario['regTrib'],
                    ],
                    'toma' => $this->montarParticipante($dados->tomador),
                    'indDest' => $nt009 ? $indicadorDestinatario : null,
                    'dest' => $nt009 ? $destinatario : null,
                    'serv' => [
                        'locPrest' => [
                            'cLocPrestacao' => $dados->servico->codigoMunicipioPrestacao,
                        ],
                        'cServ' => [
                            'cTribNac' => $dados->servico->codigoTributacaoNacional,
                            'cTribMun' => $dados->servico->codigoTributacaoMunicipal ?: null,
                            ...($nt009 ? ['cNBS' => $dados->servico->codigoNbs] : []),
                            'xDescServ' => $dados->servico->descricao,
                            ...($nt009 ? [] : ['cNBS' => $dados->servico->codigoNbs]),
                        ],
                        'comExt' => $leiaute->grupo('TCComExterior', $grupos['comExt'] ?? null, 'servico.comercio_exterior'),
                        'obra' => $leiaute->grupo('TCInfoObra', $grupos['obra'] ?? null, 'servico.obra'),
                        'atvEvento' => $leiaute->grupo('TCAtvEvento', $grupos['atvEvento'] ?? null, 'servico.evento'),
                        'infoCompl' => $leiaute->grupo('TCInfoCompl', $grupos['infoCompl'] ?? null, 'servico.informacoes_complementares'),
                    ],
                    'valores' => [
                        'vServPrest' => [
                            'vServ' => $this->formatDecimal($dados->valores->valorServico),
                        ],
                        'vDescCondIncond' => $leiaute->grupo('TCVDescCondIncond', $grupos['vDescCondIncond'] ?? null, 'descontos'),
                        'vAjusteBC' => $leiaute->grupo('TCInfoAjusteBC', $grupos['vAjusteBC'] ?? null, 'ajuste_base_calculo'),
                        'trib' => [
                            'tribMun' => [
                                'tribISSQN' => $semIss ? 4 : ($grupos['tribISSQN'] ?? 1),
                                'cPaisResult' => $grupos['cPaisResult'] ?? null,
                                'tpRetISSQN' => $dados->valores->issRetido ? 2 : 1,
                            ],
                            'tribFed' => $leiaute->grupo('TCTribFederal', $grupos['tribFed'] ?? null, 'tributos_federais'),
                            'totTrib' => $tributos,
                        ],
                    ],
                    'IBSCBS' => $this->grupoIbsCbs($dados, $leiaute, $nt009, $destinatario),
                ],
            ],
            'meta' => [
                'regime_tributario' => $blocoTributario['regime'],
            ],
        ];
    }

    /**
     * @param  array{opSimpNac: string, regApTribSN?: string, regEspTrib: string}  $regime
     * @param  array<string, mixed>  $tributos
     */
    private function validarRegime(array $regime, array $tributos): void
    {
        $opcao = $regime['opSimpNac'];
        if ($opcao === '3' && ! isset($regime['regApTribSN'])) {
            throw ValidationException::withMessages(['regApTribSN' => 'Configure o regime de apuração do Simples Nacional da ME/EPP na empresa.']);
        }

        if ($opcao === '1' && ! isset($tributos['pTotTrib']) && ! isset($tributos['vTotTrib'])) {
            throw ValidationException::withMessages(['tributos_aproximados' => 'Para não optantes, informe os totais aproximados em valores ou percentuais.']);
        }
        if (($opcao === '2' && isset($tributos['pTotTribSN'])) || ($opcao === '3' && isset($tributos['indTotTrib']))) {
            throw ValidationException::withMessages(['tributos_aproximados' => 'Os totais aproximados são incompatíveis com a opção do Simples Nacional.']);
        }
    }

    private function validarOperacao(DpsData $dados, bool $nt009, string $competencia): void
    {
        $codigo = $dados->servico->codigoTributacaoNacional;
        $grupos = $dados->grupos;
        $ibs = $dados->ibsCbs;
        $especial = LeiauteDps::especial($codigo);
        $erros = [];

        if ($especial && (! $nt009 || ! isset(TabelasFiscaisNfse::codigosDeTributacaoNacional()[$codigo]))) {
            $erros['servico.codigo_tributacao_nacional'] = 'Código não disponível nesta versão da DPS.';
        }
        if ($especial && ($dados->servico->codigoTributacaoMunicipal !== '' || (int) ($grupos['tribISSQN'] ?? 4) !== 4)) {
            $erros['servico'] = 'Operação especial não admite código de tributação municipal nem incidência de ISSQN.';
        }
        if ((str_starts_with($codigo, '99') || (int) ($grupos['tribISSQN'] ?? 1) !== 1) && $dados->valores->issRetido) {
            $erros['iss_retido'] = 'Operação sem incidência de ISSQN não admite retenção.';
        }
        if (! $nt009 && isset($grupos['vAjusteBC'])) {
            $erros['ajuste_base_calculo'] = 'O grupo vAjusteBC exige a versão 1.02.';
        }
        if (isset($grupos['vAjusteBC']['vAjusteBCIBSCBSComExt']) && ($grupos['tribISSQN'] ?? 1) != 3) {
            $erros['ajuste_base_calculo'] = 'O ajuste de comércio exterior pelo prestador exige exportação.';
        }
        if (isset($grupos['vAjusteBC']['pAjusteBCISSQN'], $grupos['vAjusteBC']['vAjusteBCISSQN'])) {
            $erros['ajuste_base_calculo'] = 'Informe o ajuste do ISSQN em valor ou em percentual.';
        }
        if ($ibs === null && ($especial || (! $nt009 && $dados->destinatario !== null))) {
            $erros['ibs_cbs'] = 'Informe IBS/CBS para esta operação.';
        }

        if ($ibs !== null) {
            $classificacao = TabelasFiscaisNfse::classificacaoTributaria($ibs->classificacaoTributaria);
            if ($competencia < '2026-01-01') {
                $erros['ibs_cbs'] = 'IBS/CBS somente pode ser declarado a partir de janeiro de 2026.';
            }
            if (! $classificacao || $classificacao['cst'] !== $ibs->situacaoTributaria) {
                $erros['ibs_cbs.classificacao_tributaria'] = 'Classificação inexistente ou incompatível com o CST da NFS-e.';
            } else {
                $exige = ! $nt009 || TabelasFiscaisNfse::exigeTributacaoIbsCbs($ibs->situacaoTributaria);
                if ($exige && ! isset(TabelasFiscaisNfse::indicadoresDeOperacao()[$ibs->indicadorOperacao])) {
                    $erros['ibs_cbs.indicador_operacao'] = 'Informe um indicador de operação válido para NFS-e.';
                }
                if (! $exige && ($ibs->indicadorOperacao !== null || isset($grupos['gIBSCBS']))) {
                    $erros['ibs_cbs'] = 'O CST não admite cIndOp nem gIBSCBS.';
                }
                if ($classificacao['exige_tributacao_regular'] !== isset($grupos['gIBSCBS']['gTribRegular'])) {
                    $erros['ibs_cbs.tributacao'] = 'Confira a exigência de tributação regular para esta classificação.';
                }
            }
            if ($nt009) {
                $locacao = str_starts_with($codigo, '9903');
                if ($locacao !== isset($grupos['imovel']['gLocacao']) || ($locacao && ! str_starts_with((string) $ibs->indicadorOperacao, '02'))) {
                    $erros['ibs_cbs.imovel'] = 'O subitem 99.03 exige gLocacao e indicador de operação iniciado em 02.';
                }
                if (($codigo === '990401') !== isset($grupos['bensMoveis'])) {
                    $erros['ibs_cbs.bens_moveis'] = 'Informe os bens móveis exclusivamente para 99.04.01.';
                }
                if (($codigo === '990501') !== isset($grupos['condominios']) || ($codigo === '990501' && ! isset($grupos['imovel']))) {
                    $erros['ibs_cbs.condominios'] = 'O subitem 99.05 exige os dados do condomínio e do imóvel.';
                }
                if (in_array($ibs->indicadorOperacao, ['020101', '020201', '020301'], true) && empty($grupos['imovel']['gUnidImob'])) {
                    $erros['ibs_cbs.imovel.gUnidImob'] = 'Informe as unidades imobiliárias desta operação.';
                }
            } elseif (isset($grupos['bensMoveis']) || isset($grupos['condominios'])) {
                $erros['ibs_cbs'] = 'Bens móveis e condomínios exigem a versão 1.02.';
            }
        }

        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
    }

    /**
     * @param  array<string, mixed>|null  $destinatario
     * @return array<string, mixed>|null
     */
    private function grupoIbsCbs(DpsData $dados, LeiauteDps $leiaute, bool $nt009, ?array $destinatario): ?array
    {
        $ibs = $dados->ibsCbs;
        if ($ibs === null) {
            return null;
        }

        $grupos = $dados->grupos;
        $classificacao = ['CST' => $ibs->situacaoTributaria, 'cClassTrib' => $ibs->classificacaoTributaria];
        $tributacao = $leiaute->grupo('TCRTCInfoTributosSitClas', $grupos['gIBSCBS'] ?? null, 'ibs_cbs.tributacao');
        $trib = $nt009
            ? $classificacao + ['gIBSCBS' => TabelasFiscaisNfse::exigeTributacaoIbsCbs($ibs->situacaoTributaria) ? ($tributacao ?? '') : null]
            : ['gIBSCBS' => $classificacao + ($tributacao ?? [])];

        $bens = isset($grupos['bensMoveis'])
            ? $leiaute->grupo('TCRTCInfoIBSCBS', ['bensMoveis' => $grupos['bensMoveis']], 'ibs_cbs')['bensMoveis']
            : null;

        return [
            'finNFSe' => $nt009 ? null : $ibs->finalidade,
            'indFinal' => $grupos['indFinal'] ?? null,
            'cIndOp' => $ibs->indicadorOperacao,
            'indDest' => $nt009 ? null : ($destinatario === null ? '0' : '1'),
            'dest' => $nt009 ? null : $destinatario,
            'imovel' => $leiaute->grupo('TCRTCInfoImovel', $grupos['imovel'] ?? null, 'ibs_cbs.imovel'),
            'bensMoveis' => $bens,
            'condominios' => $leiaute->grupo('TCRTCInfoCondominios', $grupos['condominios'] ?? null, 'ibs_cbs.condominios'),
            'valores' => ['trib' => $trib],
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
    private function montarParticipante(TomadorData $pessoa): array
    {
        $documento = $pessoa->documento;
        $tipoDocumento = strlen($documento) === 14 ? 'CNPJ' : 'CPF';

        $tomador = [
            $tipoDocumento => $documento,
            'xNome' => $pessoa->nome,
        ];

        if (filled($pessoa->logradouro)) {
            $logradouro = $this->campoEnderecoObrigatorio($pessoa->logradouro, 'logradouro', 255);
            $numero = $this->numeroEndereco($pessoa->numero);
            $bairro = $this->campoEnderecoObrigatorio($pessoa->bairro, 'bairro', 60);
            $codigoMunicipio = $this->somenteNumeros((string) $pessoa->codigoMunicipio);
            $cep = $this->somenteNumeros((string) $pessoa->cep);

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
                'xCpl' => $this->campoEnderecoOpcional($pessoa->complemento, 156),
                'xBairro' => $bairro,
            ];
        }

        $tomador['fone'] = $this->somenteNumeros($pessoa->telefone) ?: null;
        $tomador['email'] = $pessoa->email;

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
            'totTrib' => $opSimpNac === '2' ? ['indTotTrib' => 0] : ['pTotTribSN' => '0.00'],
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

    private function gerarIdDps(string $cLocEmi, string $tpInscr, string $inscricao, string $serie, string $numeroDps): string
    {
        $codigoMunicipio = str_pad($this->somenteNumeros($cLocEmi), 7, '0', STR_PAD_LEFT);
        $inscricaoNormalizada = str_pad($inscricao, 14, '0', STR_PAD_LEFT);
        $serieNormalizada = str_pad($this->somenteNumeros($serie), 5, '0', STR_PAD_LEFT);
        $numeroNormalizado = str_pad($this->somenteNumeros($numeroDps), 15, '0', STR_PAD_LEFT);

        $identificador = $codigoMunicipio.$tpInscr.$inscricaoNormalizada.$serieNormalizada.$numeroNormalizado;

        if (strlen($identificador) !== 42) {
            throw new RuntimeException(sprintf('Id da DPS deve ter 42 caracteres além do prefixo. Gerado: %d', strlen($identificador)));
        }

        return 'DPS'.$identificador;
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
