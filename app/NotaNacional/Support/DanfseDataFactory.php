<?php

namespace App\NotaNacional\Support;

use App\Models\Municipio;
use App\Models\Nfse;
use App\Models\NfseRecebida;
use App\NotaNacional\DTO\DanfseData;
use App\NotaNacional\Tabelas\TabelasFiscaisNfse;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use DOMDocument;
use Illuminate\Support\Carbon;
use SimpleXMLElement;

class DanfseDataFactory
{
    private const NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    private const UFS_IBGE = [
        '11' => 'RO', '12' => 'AC', '13' => 'AM', '14' => 'RR', '15' => 'PA', '16' => 'AP', '17' => 'TO',
        '21' => 'MA', '22' => 'PI', '23' => 'CE', '24' => 'RN', '25' => 'PB', '26' => 'PE', '27' => 'AL', '28' => 'SE', '29' => 'BA',
        '31' => 'MG', '32' => 'ES', '33' => 'RJ', '35' => 'SP',
        '41' => 'PR', '42' => 'SC', '43' => 'RS', '50' => 'MS', '51' => 'MT', '52' => 'GO', '53' => 'DF',
    ];

    public function fromNfse(Nfse $nfse): DanfseData
    {
        $nota = $this->grupoXml((string) $nfse->xml_nfse, 'infNFSe');
        $dps = $this->no($nota, 'DPS/infDPS') ?? $this->grupoXml((string) ($nfse->xml_dps ?: $nfse->xml_assinado), 'infDPS');
        $campos = $this->camposXml($nota, $dps);

        if ($dps === null && $nota === null) {
            $cedente = $nfse->cedente;
            $campos = array_replace($campos, [
                'municipio_emitente' => $this->juntar([$cedente?->cidade, $cedente?->uf]),
                'prestador' => [
                    'documento' => $this->documento((string) ($nfse->prestador_cnpj ?: $cedente?->cnpj)),
                    'nome' => $nfse->prestador_razao_social ?: $cedente?->razao_social,
                    'im' => $nfse->prestador_inscricao_municipal ?: $cedente?->im,
                    'endereco' => $this->juntar([$cedente?->endereco, $cedente?->endereco_numero, $cedente?->endereco_complemento, $cedente?->bairro], ', '),
                    'municipio' => $this->juntar([$cedente?->cidade, $cedente?->uf]),
                    'codigo_cep' => $this->cep((string) $cedente?->cep),
                    'fone' => $cedente?->telefone,
                    'email' => $cedente?->email,
                ],
                'tomador' => $nfse->tomador_nome || $nfse->tomador_documento ? [
                    'documento' => $this->documento((string) $nfse->tomador_documento),
                    'nome' => $nfse->tomador_nome,
                    'endereco' => $nfse->tomador_endereco,
                    'fone' => $nfse->tomador_telefone,
                    'email' => $nfse->tomador_email,
                ] : [],
                'descricao_servico' => $nfse->descricao_servico,
                'codigo_tributacao' => $this->juntar([$this->codigoNacional((string) $nfse->codigo_tributacao_nacional), $nfse->codigo_tributacao_municipal]),
                'codigo_nbs' => $this->codigoNbs((string) $nfse->codigo_nbs),
                'local_prestacao' => $nfse->codigo_municipio_prestacao,
                'valor_servico' => $this->dinheiro((string) $nfse->valor_servico),
                'valor_iss' => $this->dinheiro((string) $nfse->valor_iss),
                'valor_liquido' => $this->dinheiro((string) $nfse->valor_liquido),
            ]);
        }

        $campos['homologacao'] = $dps === null
            ? in_array(str($nfse->ambiente)->ascii()->lower()->value(), ['2', 'homologacao', 'producao restrita', 'producaorestrita'], true)
            : $campos['homologacao'];
        $campos['ambiente'] = $campos['ambiente'] ?: (string) $nfse->ambiente;
        $campos['numero_nfse'] = $campos['numero_nfse'] ?: (string) $nfse->numero_nfse;
        $campos['numero_dps'] = $campos['numero_dps'] ?: (string) $nfse->numero_dps;
        $campos['serie_dps'] = $campos['serie_dps'] ?: (string) $nfse->serie_dps;
        $campos['competencia'] = $campos['competencia'] ?: $this->data($nfse->competencia);
        $campos['data_emissao'] = $campos['data_emissao'] ?: $this->data($nfse->data_emissao, true);
        $campos['chave_acesso'] = $campos['chave_acesso'] ?: (string) $nfse->chave_acesso;
        $campos['status'] = $campos['status'] ?: mb_strtoupper((string) $nfse->status);

        return $this->montar($campos, (string) $nfse->status);
    }

    public function fromNfseRecebida(NfseRecebida $nota): DanfseData
    {
        $xml = $this->grupoXml((string) $nota->xml, 'infNFSe');
        $campos = $this->camposXml($xml, $this->no($xml, 'DPS/infDPS'));

        if ($xml === null) {
            $campos['prestador'] = [
                'nome' => $nota->prestador_nome,
                'documento' => $this->documento((string) $nota->prestador_documento),
            ];
            $campos['tomador'] = $nota->tomador_nome || $nota->tomador_documento ? [
                'nome' => $nota->tomador_nome,
                'documento' => $this->documento((string) $nota->tomador_documento),
            ] : [];
            $campos['valor_servico'] = $this->dinheiro((string) $nota->valor_servico);
            $campos['valor_iss'] = $this->dinheiro((string) $nota->valor_iss);
            $campos['valor_liquido'] = $this->dinheiro((string) $nota->valor_liquido);
        }

        $campos['numero_nfse'] = $campos['numero_nfse'] ?: (string) $nota->numero_nfse;
        $campos['data_emissao'] = $campos['data_emissao'] ?: $this->data($nota->data_emissao, true);
        $campos['chave_acesso'] = $campos['chave_acesso'] ?: (string) $nota->chave_acesso;

        return $this->montar($campos, (string) $nota->situacao);
    }

    /**
     * @return array<string, mixed>
     */
    private function camposXml(?SimpleXMLElement $nota, ?SimpleXMLElement $dps): array
    {
        $n = fn (string $caminho): string => $this->valor($nota, $caminho);
        $d = fn (string $caminho): string => $this->valor($dps, $caminho);
        $prestador = $this->no($dps, 'prest');
        $emitente = $this->no($nota, 'emit');
        $tomador = $this->no($dps, 'toma');
        $destinatario = $this->no($dps, 'dest') ?? $this->no($dps, 'IBSCBS/dest');
        $intermediario = $this->no($dps, 'interm');
        $municipios = $this->municipios([
            $n('emit/enderNac/cMun'), $d('cLocEmi'), $d('prest/end/endNac/cMun'), $d('toma/end/endNac/cMun'),
            $this->valor($destinatario, 'end/endNac/cMun'), $d('interm/end/endNac/cMun'),
            $d('serv/locPrest/cLocPrestacao'), $n('cLocIncid'), $n('IBSCBS/cLocalidadeIncid'),
        ]);
        $municipioEmissao = $d('cLocEmi') ?: $n('emit/enderNac/cMun');
        $municipioPrestador = $d('prest/end/endNac/cMun') ?: $n('emit/enderNac/cMun');
        $codigoNacional = $d('serv/cServ/cTribNac');
        $competencia = $d('dCompet');
        $finalidade = $d('finNFSe');
        $indicadorDestinatario = $d('indDest');

        return [
            'homologacao' => $d('tpAmb') === '2',
            'ambiente' => $this->rotulo($d('tpAmb'), ['1' => 'Produção', '2' => 'Produção Restrita']),
            'ambiente_gerador' => $this->rotulo($n('ambGer'), ['1' => 'Prefeitura', '2' => 'Sistema Nacional da NFS-e']),
            'municipio_emitente' => str_starts_with($codigoNacional, '99')
                ? '' : $this->municipio($municipios, $municipioEmissao, $n('xLocEmi'), $n('emit/enderNac/UF')),
            'ocultar_municipio_emitente' => str_starts_with($codigoNacional, '99'),
            'numero_nfse' => $n('nNFSe'),
            'chave_acesso' => preg_replace('/^NFS/', '', (string) ($nota['Id'] ?? '')),
            'competencia' => $this->data($competencia),
            'linha_pis_cofins' => $competencia !== '' && substr($competencia, 0, 10) <= '2026-12-31',
            'data_emissao' => $this->data($n('dhProc'), true),
            'numero_dps' => $d('nDPS'),
            'serie_dps' => $d('serie'),
            'data_dps' => $this->data($d('dhEmi'), true),
            'emitente' => $this->rotulo($d('tpEmit'), ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário']),
            'status' => $this->rotulo($n('cStat'), [
                '100' => 'NFS-e Gerada', '102' => 'NFS-e de Decisão Judicial', '103' => 'NFS-e Avulsa', '107' => 'NFS-e MEI',
            ]),
            'finalidade' => $this->dominio('finNFSe', $finalidade !== '' ? $finalidade : $d('IBSCBS/finNFSe')),
            'prestador' => $this->participante($prestador, $municipios, $emitente, $municipioPrestador === $municipioEmissao ? $n('xLocEmi') : ''),
            'simples_nacional' => $this->dominio('opSimpNac', $d('prest/regTrib/opSimpNac')),
            'regime_simples' => $this->dominio('regApTribSN', $d('prest/regTrib/regApTribSN')),
            'tomador' => $this->participante($tomador, $municipios),
            'destinatario' => $this->participante($destinatario, $municipios),
            'destinatario_tomador' => ($indicadorDestinatario !== '' ? $indicadorDestinatario : $d('IBSCBS/indDest')) === '0' && $tomador !== null,
            'intermediario' => $this->participante($intermediario, $municipios),
            'codigo_tributacao' => $this->juntar([$this->codigoNacional($codigoNacional), $d('serv/cServ/cTribMun')]),
            'codigo_nbs' => $this->codigoNbs($d('serv/cServ/cNBS')),
            'local_prestacao' => $this->juntar([
                $this->municipio($municipios, $d('serv/locPrest/cLocPrestacao'), $n('xLocPrestacao')),
                $d('serv/locPrest/cPaisPrestacao'),
            ]),
            'descricao_codigo_tributacao' => $n('xTribMun') ?: ($n('xTribNac') ?: (TabelasFiscaisNfse::codigosDeTributacaoNacional()[$codigoNacional] ?? '')),
            'descricao_servico' => $d('serv/cServ/xDescServ'),
            ...$this->tributacaoMunicipal($nota, $dps, $municipios),
            ...$this->tributacaoFederal($dps),
            ...$this->tributacaoIbsCbs($nota, $dps, $municipios),
            'valor_servico' => $this->dinheiro($d('valores/vServPrest/vServ')),
            'desconto_incondicionado' => $this->dinheiro($d('valores/vDescCondIncond/vDescIncond')),
            'desconto_condicionado' => $this->dinheiro($d('valores/vDescCondIncond/vDescCond')),
            'total_retencoes' => $this->dinheiro($n('valores/vTotalRet')),
            'valor_liquido' => $this->dinheiro($n('valores/vLiq')),
            'informacoes_complementares' => $this->informacoesComplementares($nota, $dps),
            'totais_aproximados' => $this->totaisAproximados($nota, $dps),
        ];
    }

    /**
     * @param  array<string, array{nome: string, uf: string}>  $municipios
     * @return array<string, string>
     */
    private function participante(?SimpleXMLElement $pessoa, array $municipios, ?SimpleXMLElement $emitente = null, string $nomeMunicipio = ''): array
    {
        if ($pessoa === null && $emitente === null) {
            return [];
        }

        $p = fn (string $tag): string => $this->valor($pessoa, $tag) ?: $this->valor($emitente, $tag);
        $endereco = $this->no($pessoa, 'end') ?? $this->no($emitente, 'enderNac');
        $end = fn (string $tag): string => $this->valor($endereco, $tag);
        $codigo = $end('endNac/cMun') ?: $end('cMun');
        $cep = $end('endNac/CEP') ?: $end('CEP');

        return [
            'documento' => $this->documento($p('CNPJ') ?: $p('CPF')) ?: $p('NIF'),
            'nome' => $p('xNome'),
            'im' => $p('IM'),
            'fone' => $p('fone'),
            'municipio' => $end('endExt/xCidade') !== ''
                ? $this->juntar([$end('endExt/xCidade'), $end('endExt/xEstProvReg')])
                : $this->municipio($municipios, $codigo, $nomeMunicipio, $end('UF')),
            'codigo_cep' => $this->juntar([$codigo, $this->cep($cep) ?: $end('endExt/cEndPost')]),
            'endereco' => $this->juntar([$end('xLgr'), $end('nro'), $end('xCpl'), $end('xBairro')], ', '),
            'email' => $p('email'),
        ];
    }

    /**
     * @param  array<string, array{nome: string, uf: string}>  $municipios
     * @return array<string, string|bool>
     */
    private function tributacaoMunicipal(?SimpleXMLElement $nota, ?SimpleXMLElement $dps, array $municipios): array
    {
        $n = fn (string $tag): string => $this->valor($nota, 'valores/'.$tag);
        $m = fn (string $tag): string => $this->valor($dps, 'valores/trib/tribMun/'.$tag);
        $tipo = $m('tribISSQN');
        $ajusteBase = $n('vCalcAjusteBCISSQN');
        $deducaoApurada = $n('vCalcDR');

        return [
            'operacao_sem_iss' => $tipo === '4',
            'tipo_iss' => $this->dominio('tribISSQN', $tipo),
            'local_incidencia_iss' => $this->juntar([
                $this->municipio($municipios, $this->valor($nota, 'cLocIncid'), $this->valor($nota, 'xLocIncid')),
                $m('cPaisResult'),
            ]),
            'regime_especial_iss' => $this->dominio('regEspTrib', $this->valor($dps, 'prest/regTrib/regEspTrib')),
            'imunidade_iss' => $this->rotulo($m('tpImunidade'), [
                '0' => 'Imunidade (tipo não informado)',
                '1' => 'Patrimônio, renda ou serviços, uns dos outros',
                '2' => 'Templos de qualquer culto',
                '3' => 'Patrimônio, renda ou serviços de partidos, sindicatos e entidades sem fins lucrativos',
                '4' => 'Livros, jornais, periódicos e o papel destinado a sua impressão',
                '5' => 'Fonogramas e videofonogramas musicais produzidos no Brasil',
            ]),
            'exigibilidade_iss' => $this->rotulo($m('exigSusp/tpSusp'), [
                '1' => 'Exigibilidade Suspensa por Decisão Judicial',
                '2' => 'Exigibilidade Suspensa por Processo Administrativo',
            ]),
            'processo_suspensao_iss' => $m('exigSusp/nProcesso'),
            'beneficio_municipal' => $this->rotulo($n('tpBM'), [
                '1' => 'Isenção', '2' => 'Redução da BC em percentual', '3' => 'Redução da BC em reais', '4' => 'Alíquota Diferenciada',
            ]),
            'calculo_beneficio' => $this->dinheiro($n('vCalcBM') ?: $m('BM/vRedBCBM')),
            'deducoes_iss' => $ajusteBase !== '' ? $this->dinheiro($ajusteBase) : $this->somar(
                $deducaoApurada !== '' ? $deducaoApurada : $this->valor($dps, 'valores/vDedRed/vDR'),
                $this->valor($nota, 'IBSCBS/valores/vCalcReeRepRes'),
            ),
            'base_iss' => $this->dinheiro($n('vBC')),
            'aliquota_iss' => $this->percentual($n('pAliqAplic')),
            'retencao_iss' => $this->dominio('tpRetISSQN', $m('tpRetISSQN')),
            'valor_iss' => $this->dinheiro($n('vISSQN')),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function tributacaoFederal(?SimpleXMLElement $dps): array
    {
        $f = fn (string $tag): string => $this->valor($dps, 'valores/trib/tribFed/'.$tag);
        $tipoRetencao = $f('piscofins/tpRetPisCofins');
        $pis = $f('piscofins/vPis');
        $cofins = $f('piscofins/vCofins');
        $csll = $f('vRetCSLL');

        return [
            'irrf' => $this->dinheiro($f('vRetIRRF')),
            'previdencia_retida' => $this->dinheiro($f('vRetCP')),
            'contribuicoes_retidas' => $tipoRetencao === '1' ? $this->somar($csll, $pis, $cofins) : $this->dinheiro($csll),
            'pis_proprio' => $this->dinheiro($tipoRetencao === '1' ? '0.00' : $pis),
            'cofins_proprio' => $this->dinheiro($tipoRetencao === '1' ? '0.00' : $cofins),
            'descricao_retencao_federal' => $this->rotulo($tipoRetencao, [
                '0' => 'PIS/COFINS/CSLL Não Retidos',
                '1' => 'PIS/COFINS Retidos',
                '2' => 'PIS/COFINS Não Retidos',
                '3' => 'PIS/COFINS/CSLL Retidos',
                '4' => 'PIS/COFINS Retidos, CSLL Não Retido',
                '5' => 'PIS Retido, COFINS/CSLL Não Retidos',
                '6' => 'COFINS Retido, PIS/CSLL Não Retidos',
                '7' => 'PIS Não Retido, COFINS/CSLL Retidos',
                '8' => 'PIS/COFINS Não Retidos, CSLL Retido',
                '9' => 'COFINS Não Retido, PIS/CSLL Retidos',
            ]),
        ];
    }

    /**
     * @param  array<string, array{nome: string, uf: string}>  $municipios
     * @return array<string, string>
     */
    private function tributacaoIbsCbs(?SimpleXMLElement $nota, ?SimpleXMLElement $dps, array $municipios): array
    {
        $ibsCbs = $this->no($nota, 'IBSCBS');
        $i = fn (string $tag): string => $this->valor($ibsCbs, $tag);
        $d = fn (string $tag): string => $this->valor($dps, $tag);
        $tributacao = $this->no($dps, 'IBSCBS/valores/trib/gIBSCBS');
        $localidade = $i('cLocalidadeIncid');
        $ibs = $i('totCIBS/gIBS/vIBSTot');
        $cbs = $i('totCIBS/gCBS/vCBS');
        $ajusteBase = $i('valores/vCalcAjusteBCIBSCBS');

        return [
            'ibscbs_cst_classtrib' => $this->juntar([$this->valor($tributacao, 'CST'), $this->valor($tributacao, 'cClassTrib')]),
            'ibscbs_indicador_operacao' => $this->juntar([
                $d('IBSCBS/cIndOp'), $localidade, $this->municipio($municipios, $localidade, $i('xLocalidadeIncid')),
            ]),
            'ibscbs_exclusoes' => $ibsCbs === null ? '' : $this->somar(
                $d('valores/vDescCondIncond/vDescIncond'),
                $ajusteBase !== '' ? $ajusteBase : $i('valores/vCalcReeRepRes'),
                $this->valor($nota, 'valores/vISSQN'),
                $d('valores/trib/tribFed/piscofins/vPis'),
                $d('valores/trib/tribFed/piscofins/vCofins'),
            ),
            'ibscbs_base' => $this->dinheiro($i('valores/vBC')),
            'ibscbs_reducoes_aliquota' => $this->juntarPosicoes([
                $this->percentual($i('valores/uf/pRedAliqUF')),
                $this->percentual($i('valores/mun/pRedAliqMun')),
                $this->percentual($i('valores/fed/pRedAliqCBS')),
            ]),
            'ibs_aliquotas' => $this->juntarPosicoes([
                $this->percentual($i('valores/uf/pIBSUF')),
                $this->percentual($i('valores/mun/pIBSMun')),
            ]),
            'ibs_aliquota_efetiva_municipal' => $this->percentual($i('valores/mun/pAliqEfetMun')),
            'ibs_valor_municipal' => $this->dinheiro($i('totCIBS/gIBS/gIBSMunTot/vIBSMun')),
            'ibs_aliquota_efetiva_estadual' => $this->percentual($i('valores/uf/pAliqEfetUF')),
            'ibs_valor_estadual' => $this->dinheiro($i('totCIBS/gIBS/gIBSUFTot/vIBSUF')),
            'ibs_valor' => $this->dinheiro($ibs),
            'cbs_aliquota' => $this->percentual($i('valores/fed/pCBS')),
            'cbs_aliquota_efetiva' => $this->percentual($i('valores/fed/pAliqEfetCBS')),
            'cbs_valor' => $this->dinheiro($cbs),
            'ibscbs_total' => $this->somar($ibs, $cbs),
            'valor_liquido_com_ibscbs' => $this->dinheiro($i('totCIBS/vTotNF')),
        ];
    }

    private function informacoesComplementares(?SimpleXMLElement $nota, ?SimpleXMLElement $dps): string
    {
        $d = fn (string $caminho): string => $this->valor($dps, $caminho);
        $itens = $this->no($dps, 'serv/infoCompl/gItemPed/xItemPed');
        $numeros = [];

        if ($itens !== null) {
            foreach ($itens as $item) {
                $numeros[] = trim((string) $item);
            }
        }

        $campos = [
            'Inf. Cont.' => $d('serv/infoCompl/xInfComp'),
            'NFS-e Subst.' => $d('subst/chSubstda'),
            'Doc. Ref.' => $d('serv/infoCompl/docRef'),
            'Cod. Obra' => $d('serv/obra/cObra'),
            'Insc. Imob.' => $d('IBSCBS/imovel/inscImobFisc') ?: $d('serv/obra/inscImobFisc'),
            'Cod. Evt.' => $d('serv/atvEvento/idAtvEvt'),
            'Doc. Tec.' => $d('serv/infoCompl/idDocTec'),
            'Núm. Ped.' => $d('serv/infoCompl/xPed'),
            'Item Ped.' => $this->juntar($numeros, ', '),
            'Inf. A. T. Mun.' => $this->valor($nota, 'xOutInf'),
        ];

        $partes = [];
        foreach ($campos as $titulo => $valor) {
            if ($valor !== '') {
                $partes[] = $titulo.': '.$valor;
            }
        }

        return implode(' | ', $partes);
    }

    private function totaisAproximados(?SimpleXMLElement $nota, ?SimpleXMLElement $dps): string
    {
        $totais = $this->no($dps, 'valores/trib/totTrib') ?? $this->no($nota, 'totTrib');
        $monetario = $this->no($totais, 'vTotTrib');
        $percentual = $this->no($totais, 'pTotTrib');
        $tributos = [];

        foreach (['Fed' => 'Federais', 'Est' => 'Estaduais', 'Mun' => 'Municipais'] as $sufixo => $titulo) {
            $valor = $monetario !== null
                ? $this->dinheiro($this->valor($monetario, 'vTotTrib'.$sufixo))
                : $this->percentual($this->valor($percentual, 'pTotTrib'.$sufixo));
            $tributos[] = $titulo.': '.($valor ?: '-');
        }

        $simples = $this->percentual($this->valor($totais, 'pTotTribSN'));
        if ($simples !== '') {
            $tributos[] = 'Simples Nacional: '.$simples;
        }

        return 'Totais Aproximados dos Tributos cf. Lei nº 12.741/2012: '.implode(' | ', $tributos);
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function montar(array $campos, string $situacao): DanfseData
    {
        $marca = match ($situacao) {
            Nfse::STATUS_CANCELADA => 'CANCELADA',
            Nfse::STATUS_SUBSTITUIDA => 'SUBSTITUÍDA',
            NfseRecebida::SITUACAO_BLOQUEADA => 'BLOQUEADA',
            default => null,
        };

        $campos['status'] = $marca ?? $campos['status'];

        return new DanfseData($campos, $marca !== null, $marca);
    }

    private function grupoXml(string $xml, string $grupo): ?SimpleXMLElement
    {
        if (trim($xml) === '') {
            return null;
        }

        $documento = new DOMDocument;
        if (! $documento->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $documento->doctype !== null) {
            return null;
        }

        $elemento = $documento->getElementsByTagNameNS(self::NAMESPACE, $grupo)->item(0)
            ?? $documento->getElementsByTagNameNS('', $grupo)->item(0);

        return $elemento === null ? null : simplexml_import_dom($elemento);
    }

    private function no(?SimpleXMLElement $no, string $caminho): ?SimpleXMLElement
    {
        foreach (explode('/', $caminho) as $tag) {
            $no = $no?->children(self::NAMESPACE)->$tag ?? $no?->children()->$tag ?? null;
        }

        return $no;
    }

    private function valor(?SimpleXMLElement $no, string $caminho): string
    {
        return trim((string) $this->no($no, $caminho));
    }

    /**
     * @param  list<string>  $codigos
     * @return array<string, array{nome: string, uf: string}>
     */
    private function municipios(array $codigos): array
    {
        $codigos = array_unique(array_filter($codigos, fn (string $codigo): bool => preg_match('/^[1-5][0-9]{6}$/D', $codigo) === 1));

        if ($codigos === []) {
            return [];
        }

        return Municipio::query()->whereIn('codigo_ibge', $codigos)->get(['codigo_ibge', 'nome', 'uf'])
            ->keyBy('codigo_ibge')->map(fn (Municipio $municipio): array => ['nome' => $municipio->nome, 'uf' => $municipio->uf])
            ->all();
    }

    /**
     * @param  array<string, array{nome: string, uf: string}>  $municipios
     */
    private function municipio(array $municipios, string $codigo, string $nome = '', string $uf = ''): string
    {
        if (preg_match('/^\d{7}$/D', $codigo) === 1) {
            $nome = $nome ?: ($municipios[$codigo]['nome'] ?? $codigo);
            $uf = $uf ?: ($municipios[$codigo]['uf'] ?? self::UFS_IBGE[substr($codigo, 0, 2)] ?? '');
        }

        return $this->juntar([$nome, $uf]);
    }

    private function data(CarbonInterface|string|null $valor, bool $comHora = false): string
    {
        if ($valor === null || $valor === '') {
            return '';
        }

        try {
            $data = $valor instanceof CarbonInterface ? $valor : Carbon::parse($valor);

            return $data->format($comHora ? 'd/m/Y H:i:s' : 'd/m/Y');
        } catch (InvalidFormatException) {
            return '';
        }
    }

    private function dominio(string $campo, string $codigo): string
    {
        return $this->rotulo($codigo, TabelasFiscaisNfse::dominio($campo));
    }

    /**
     * @param  array<array-key, string>  $opcoes
     */
    private function rotulo(string $codigo, array $opcoes): string
    {
        return $opcoes[$codigo] ?? $codigo;
    }

    /**
     * @param  list<?string>  $partes
     */
    private function juntar(array $partes, string $separador = ' / '): string
    {
        return implode($separador, array_filter($partes, fn (?string $parte): bool => $parte !== null && trim($parte) !== ''));
    }

    /**
     * @param  list<string>  $partes
     */
    private function juntarPosicoes(array $partes): string
    {
        return $this->juntar($partes) === '' ? '' : implode(' / ', array_map(fn (string $parte): string => $parte === '' ? '-' : $parte, $partes));
    }

    private function documento(string $documento): string
    {
        return match (true) {
            preg_match('/^[A-Z0-9]{12}[0-9]{2}$/D', $documento) === 1 => preg_replace('/^(.{2})(.{3})(.{3})(.{4})(.{2})$/', '$1.$2.$3/$4-$5', $documento),
            preg_match('/^[0-9]{11}$/D', $documento) === 1 => preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $documento),
            default => $documento,
        };
    }

    private function cep(string $cep): string
    {
        return preg_replace('/^(\d{2})(\d{3})(\d{3})$/D', '$1.$2-$3', $cep);
    }

    private function codigoNacional(string $codigo): string
    {
        return preg_replace('/^(\d{2})(\d{2})(\d{2})$/D', '$1.$2.$3', $codigo);
    }

    private function codigoNbs(string $codigo): string
    {
        return preg_replace('/^(\d)(\d{4})(\d{2})(\d{2})$/D', '$1.$2.$3.$4', $codigo);
    }

    private function percentual(string $valor): string
    {
        if ($valor === '') {
            return '';
        }

        [$inteiro, $decimal] = array_pad(explode('.', $valor, 2), 2, '');

        return $inteiro.','.str_pad(rtrim($decimal, '0'), 2, '0').'%';
    }

    private function dinheiro(string $valor): string
    {
        return $this->somar($valor);
    }

    private function somar(string ...$valores): string
    {
        $centavos = null;

        foreach ($valores as $valor) {
            if (preg_match('/^-?\d{1,15}(?:\.\d{1,2})?$/D', $valor) !== 1) {
                continue;
            }

            [$inteiro, $decimal] = array_pad(explode('.', ltrim($valor, '-'), 2), 2, '');
            $parcela = (int) $inteiro * 100 + (int) str_pad($decimal, 2, '0');
            $centavos = ($centavos ?? 0) + (str_starts_with($valor, '-') ? -$parcela : $parcela);
        }

        if ($centavos === null) {
            return '';
        }

        $reais = number_format(intdiv(abs($centavos), 100), 0, ',', '.');
        $decimal = str_pad((string) (abs($centavos) % 100), 2, '0', STR_PAD_LEFT);

        return ($centavos < 0 ? '-' : '').'R$ '.$reais.','.$decimal;
    }
}
