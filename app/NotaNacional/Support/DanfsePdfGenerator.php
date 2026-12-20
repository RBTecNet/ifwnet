<?php

namespace App\NotaNacional\Support;

use App\Models\Nfse;
use App\NotaNacional\DTO\DanfseData;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use FPDF;

class DanfsePdfGenerator
{
    private const MARGEM = 2.0;

    private const ALTURA_LINHA = 6.5;

    private const ALTURA_AVISO = 3.5;

    private const INICIO_SECOES = 43.0;

    private const INICIO_CANHOTO = 283.5;

    private const LARGURA = 206.0;

    private const COLUNA = self::LARGURA / 4;

    public function __construct(
        private readonly DanfseDataFactory $factory,
    ) {}

    public function generate(Nfse $nfse): string
    {
        return $this->generateFromData($this->factory->fromNfse($nfse));
    }

    public function generateFromData(DanfseData $dados): string
    {
        $campos = $dados->campos;
        $pdf = new class('P', 'mm', 'A4') extends FPDF
        {
            public function marcaDagua(string $texto): void
            {
                $this->SetFont('Arial', '', 50);
                $this->SetTextColor(166);
                $x = $this->w / 2;
                $y = $this->h / 2;
                $this->_out(sprintf('q %.5F %.5F %.5F %.5F %.3F %.3F cm', M_SQRT1_2, M_SQRT1_2, -M_SQRT1_2, M_SQRT1_2, $x * $this->k, $y * $this->k));
                $this->Text(-$this->GetStringWidth($texto) / 2, $this->h + 5, $texto);
                $this->_out('Q');
                $this->SetTextColor(0);
            }
        };
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCompression(false);
        $pdf->SetMargins(self::MARGEM, self::MARGEM, self::MARGEM);
        $pdf->SetTitle('DANFSe '.($campos['numero_nfse'] ?? '-'), true);
        $fonteConteudo = $this->carregarFontes($pdf);
        $pdf->AddPage();
        $pdf->SetLineWidth(0.5 * 25.4 / 72);

        $this->desenharCabecalho($pdf, $campos, $fonteConteudo);
        if ($dados->cancelada) {
            $pdf->marcaDagua($this->texto($dados->textoTarja ?? 'CANCELADA'));
        }

        $y = self::INICIO_SECOES;
        $especial = $campos['especial'];
        $detalhes = $campos['detalhes'];
        $compactar = $especial && count($detalhes['unidades']) + count($detalhes['cobrancas']) + count($detalhes['descontos']) > 8;
        $prestador = $campos['prestador'] ?? [];
        $tomador = $campos['tomador'] ?? [];
        $destinatario = $campos['destinatario'] ?? [];
        $intermediario = $campos['intermediario'] ?? [];
        $this->participante($pdf, $fonteConteudo, $y, $especial ? 'FORNECEDOR' : 'PRESTADOR / FORNECEDOR', $prestador, ! $especial, $compactar);
        $this->linha($pdf, $fonteConteudo, $y, [
            ['Simples Nacional na Data de Competência', $campos['simples_nacional']],
            ['Regime de Apuração Tributária pelo SN', $campos['regime_simples'], 2],
            ['Reg. Apur. Tributária pelo SN para IBS/CBS', $campos['regime_ibs_sn']],
        ]);

        if ($tomador === []) {
            $this->titulo($pdf, $y, 'TOMADOR/ADQUIRENTE DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e');
        } else {
            $this->participante($pdf, $fonteConteudo, $y, $especial ? 'ADQUIRENTE' : 'TOMADOR / ADQUIRENTE', $tomador, ! $especial, $compactar);
        }

        if ($campos['destinatario_tomador'] ?? false) {
            $this->titulo($pdf, $y, 'O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO');
        } elseif ($destinatario === []) {
            $this->titulo($pdf, $y, 'DESTINATÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e');
        } else {
            $this->participante($pdf, $fonteConteudo, $y, 'DESTINATÁRIO DA OPERAÇÃO', $destinatario, false, $compactar);
        }

        if ($intermediario === []) {
            $this->titulo($pdf, $y, 'INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e');
        } else {
            $this->participante($pdf, $fonteConteudo, $y, 'INTERMEDIÁRIO DA OPERAÇÃO', $intermediario, ! $especial, $compactar);
        }

        $espacoRecuperado = self::INICIO_SECOES + 13 * self::ALTURA_LINHA - $y;
        $alturaDescricao = $especial ? ($compactar ? 13 : 17 + $espacoRecuperado / 3) : 31 + $espacoRecuperado / 2;
        $this->desenharServico($pdf, $fonteConteudo, $y, $campos, $alturaDescricao);
        if ($especial) {
            $this->desenharDetalhes($pdf, $fonteConteudo, $y, $detalhes);
        }
        $this->desenharTributos($pdf, $fonteConteudo, $y, $campos);
        $this->desenharTotais($pdf, $fonteConteudo, $y, $campos);
        $this->desenharRodape($pdf, $fonteConteudo, $y, $campos);

        $pdf->SetLineWidth(25.4 / 72);
        $pdf->Rect(self::MARGEM, self::MARGEM, self::LARGURA, $pdf->GetPageHeight() - 2 * self::MARGEM);

        return $pdf->Output('S');
    }

    private function carregarFontes(FPDF $pdf): string
    {
        $diretorio = storage_path('app/private/nfse/fonts');

        foreach (['' => 'arial.json', 'B' => 'arialbd.json'] as $estilo => $arquivo) {
            if (is_file($diretorio.'/'.$arquivo)) {
                $pdf->AddFont('Arial', $estilo, $arquivo, $diretorio);
            }
        }

        if (is_file($diretorio.'/micross.json')) {
            $pdf->AddFont('Microsoft Sans Serif', '', 'micross.json', $diretorio);

            return 'Microsoft Sans Serif';
        }

        return 'Arial';
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function desenharCabecalho(FPDF $pdf, array $campos, string $fonte): void
    {
        $pdf->SetFillColor(242);
        $pdf->Rect(self::MARGEM, self::MARGEM, self::LARGURA, 12.5, 'F');
        $pdf->Image(resource_path('logo-nfse.png'), 4.9, 4.4, 40);
        $this->textoEm($pdf, 'Arial', 'B', 9, 52, 2.3, 104, 3.5, $campos['especial'] ? 'DANFSe Especial v1.0' : 'DANFSe v2.1', 'C');
        $this->textoEm($pdf, 'Arial', 'B', 9, 52, 5.8, 104, 3.5, 'Documento Auxiliar da NFS-e', 'C');

        if ($campos['homologacao'] ?? false) {
            $pdf->SetTextColor(255, 0, 0);
            $this->textoEm($pdf, 'Arial', 'B', 9, 52, 9.5, 104, 3.5, 'NFS-e SEM VALIDADE JURÍDICA', 'C');
            $pdf->SetTextColor(0);
        }

        if ($campos['especial']) {
            $this->textoEm($pdf, $fonte, '', 8, 157.5, 3.5, 49, 3.6, 'Operação Não Sujeita ao ISSQN');
        } else {
            $this->textoEm($pdf, $fonte, '', 8, 157.5, 2.5, 49, 3.6, 'Município: '.($campos['municipio_emitente'] ?: '-'));
            $this->textoEm($pdf, $fonte, '', 6, 157.5, 6.5, 49, 2.9, 'Ambiente Gerador: '.($campos['ambiente_gerador'] ?: '-'));
        }
        $this->textoEm($pdf, $fonte, '', 6, 157.5, 9.7, 49, 2.9, 'Tipo de Ambiente: '.($campos['ambiente'] ?: '-'));

        $this->divisoria($pdf, 14.5);
        $y = 15.3;
        $this->linha($pdf, $fonte, $y, [['CHAVE DE ACESSO DA NFS-E', $campos['chave_acesso'], 3]], 7);
        $this->linha($pdf, $fonte, $y, [
            ['NÚMERO DA NFS-E', $campos['numero_nfse']],
            ['COMPETÊNCIA DA NFS-E', $campos['competencia']],
            ['DATA E HORA DA EMISSÃO DA NFS-E', $campos['data_emissao']],
        ], 7);
        $this->linha($pdf, $fonte, $y, [
            ['NÚMERO DA DPS', $campos['numero_dps']],
            ['SÉRIE DA DPS', $campos['serie_dps']],
            ['DATA E HORA DA EMISSÃO DA DPS', $campos['data_dps']],
        ], 7);
        $this->linha($pdf, $fonte, $y, [
            ['EMITENTE DA NFS-E', $campos['emitente'], 1, true],
            ['SITUAÇÃO DA NFS-E', $campos['status']],
            ['FINALIDADE', $campos['finalidade']],
        ], 7);

        if (NfseXmlMetadataExtractor::chaveValida($campos['chave_acesso'])) {
            $this->renderizarQrCode($pdf, 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave='.$campos['chave_acesso'], 174.8, 16.7, 15.2);
        }

        foreach ([
            'A autenticidade desta NFS-e pode ser verificada',
            'pela leitura deste código QR ou pela consulta',
            'da chave de acesso no portal nacional da NFS-e',
        ] as $indice => $linha) {
            $this->textoEm($pdf, $fonte, '', 6, 157.2, 33.6 + $indice * 2.4, 49, 2.4, $linha);
        }
    }

    /**
     * @param  array<string, ?string>  $dados
     */
    private function participante(FPDF $pdf, string $fonte, float &$y, string $titulo, array $dados, bool $inscricao = true, bool $compactar = false): void
    {
        $this->linha($pdf, $fonte, $y, [
            [$titulo],
            ['CNPJ / CPF / NIF', $dados['documento'] ?? ''],
            $inscricao ? ['Indicador Municipal (Inscrição)', $dados['im'] ?? ''] : [''],
            ['Telefone', $dados['fone'] ?? ''],
        ]);
        $this->linha($pdf, $fonte, $y, [
            ['Nome / Nome Empresarial', $dados['nome'] ?? '', 2],
            ['Município / Sigla UF', $dados['municipio'] ?? ''],
            ['Código IBGE / CEP', $dados['codigo_cep'] ?? ''],
        ]);
        if ($compactar) {
            return;
        }
        $this->linha($pdf, $fonte, $y, [
            ['Endereço', $dados['endereco'] ?? '', 2],
            ['E-mail', $dados['email'] ?? '', 2],
        ]);
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function desenharServico(FPDF $pdf, string $fonte, float &$y, array $campos, float $alturaDescricao): void
    {
        $this->linha($pdf, $fonte, $y, [
            [$campos['especial'] ? 'OPERAÇÃO / FORNECIMENTO' : 'SERVIÇO PRESTADO'],
            [$campos['especial'] ? 'Código de Tributação Nacional' : 'Código de Tributação Nacional / Municipal', $campos['codigo_tributacao']],
            ['Código da NBS', $campos['codigo_nbs']],
            [$campos['especial'] ? 'Local da Operação / Sigla UF / País' : 'Local da Prestação / Sigla UF / País', $campos['local_prestacao']],
        ]);
        $descricao = $campos['descricao_codigo_tributacao'] ?: '-';
        $this->textoEm($pdf, $fonte, '', 7, 3, $y, $campos['especial'] ? 102 : 204, 3.2, $descricao);
        if ($campos['especial']) {
            $this->textoEm($pdf, $fonte, '', 7, 105, $y, 102, 3.2, $campos['descricao_nbs'] ?: '-');
        }
        if ($campos['atividade_sn'] !== '') {
            $y += 3.4;
            $this->textoEm($pdf, $fonte, '', 7, 3, $y, 204, 3.2, 'Código da Atividade do Simples Nacional: '.$campos['atividade_sn']);
        }
        $this->textoEm($pdf, 'Arial', 'B', 6, 3, $y + 3.3, 204, 3, $campos['especial'] ? 'Descrição da Operação' : 'Descrição do Serviço');
        $this->multilinha($pdf, $fonte, $y + 6.4, $alturaDescricao - 7, $campos['descricao_servico'] ?: '-');
        $y += $alturaDescricao;
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function desenharDetalhes(FPDF $pdf, string $fonte, float &$y, array $campos): void
    {
        if ($campos['municipio'] !== '' || $campos['unidades']) {
            $this->linha($pdf, $fonte, $y, [
                ['IMÓVEIS OBJETO DA OPERAÇÃO'],
                ['Código IBGE / Município / Sigla UF', $campos['municipio'], 2],
                ['Data de Vencimento Original', $campos['vencimento']],
            ]);
            if ($campos['copropriedade'] !== '') {
                $this->linha($pdf, $fonte, $y, [
                    ['Percentual de Copropriedade', $campos['copropriedade']],
                    ['Valor Total da Operação com Bem Imóvel', $campos['valor_operacao']],
                    ['Valor Total do Desconto Incondicionado', $campos['incondicionado']],
                    ['Valor Total do Desconto Condicionado', $campos['condicionado']],
                ]);
            }
            $this->lista($pdf, $fonte, $y, ['CIB(s) / Endereço(s)', 'Inscrição(ões) Imobiliária(s)'], $campos['unidades']);
        }
        if ($campos['bens']) {
            $this->titulo($pdf, $y, 'BENS MÓVEIS OBJETO DA OPERAÇÃO');
            $this->lista($pdf, $fonte, $y, ['Código NCM do(s) Bem(ns) Móvel(is)', 'Descrição do(s) Bem(ns) Móvel(is)', 'Quantidade do(s) Bem(ns) Móvel(is)'], $campos['bens'], 10);
        }
        if ($campos['cobrancas'] || $campos['descontos']) {
            $this->linha($pdf, $fonte, $y, [
                ['OPERAÇÕES DE CONDOMÍNIOS'], ['', '', 2], ['Data de Vencimento Original', $campos['vencimento_condominio']],
            ]);
            $this->lista($pdf, $fonte, $y, ['Tipo(s) de Cobrança', 'Descrição do(s) Tipo(s) de Cobrança', 'Valor da(s) Cobrança(s)'], $campos['cobrancas']);
            $this->lista($pdf, $fonte, $y, ['Tipo(s) de Desconto', 'Descrição do(s) Tipo(s) de Desconto', 'Valor do(s) Desconto(s)'], $campos['descontos']);
        }
    }

    /**
     * @param  list<string>  $rotulos
     * @param  list<list<string>>  $linhas
     */
    private function lista(FPDF $pdf, string $fonte, float &$y, array $rotulos, array $linhas, int $limite = 5): void
    {
        if (! $linhas) {
            return;
        }
        $larguras = count($rotulos) === 2 ? [3, 1] : [1, 2, 1];
        foreach ([$rotulos, ...array_slice($linhas, 0, $limite)] as $indice => $linha) {
            $x = self::MARGEM;
            foreach ($linha as $coluna => $valor) {
                $largura = self::COLUNA * $larguras[$coluna];
                $this->textoEm($pdf, $indice ? $fonte : 'Arial', $indice ? '' : 'B', $indice ? 7 : 6, $x + 0.8, $y, $largura - 1.6, 3, $valor === '' ? '-' : $valor);
                $x += $largura;
            }
            $y += 3;
        }
        if (count($linhas) > $limite) {
            $this->textoEm($pdf, $fonte, '', 7, 3, $y, 204, 3, '(...)');
            $y += 3;
        }
    }

    /** @param array<string, mixed> $campos */
    private function desenharTributos(FPDF $pdf, string $fonte, float &$y, array $campos): void
    {
        if (! $campos['especial'] && $campos['operacao_sem_iss']) {
            $this->titulo($pdf, $y, 'TRIBUTAÇÃO MUNICIPAL (ISSQN) - OPERAÇÃO NÃO SUJEITA AO ISSQN');
        } elseif (! $campos['especial']) {
            $this->linha($pdf, $fonte, $y, [
                ['TRIBUTAÇÃO MUNICIPAL (ISSQN)'],
                ['Tipo de Tributação do ISSQN', $campos['tipo_iss']],
                ['Município / Sigla UF / País de Incidência do ISSQN', $campos['local_incidencia_iss'], 2],
            ]);
            if ($campos['regime_especial_iss'] !== '' || $campos['imunidade_iss'] !== '' || $campos['exigibilidade_iss'] !== '' || $campos['processo_suspensao_iss'] !== '') {
                $this->linha($pdf, $fonte, $y, [
                    ['Regime Especial de Tributação do ISSQN', $campos['regime_especial_iss']],
                    ['Tipo de Imunidade do ISSQN', $campos['imunidade_iss']],
                    ['Suspensão da Exigibilidade do ISSQN', $campos['exigibilidade_iss']],
                    ['Número do Processo de Suspensão', $campos['processo_suspensao_iss']],
                ]);
            }
            if ($campos['beneficio_municipal'] !== '' || $campos['calculo_beneficio'] !== '' || $campos['deducoes_iss'] !== '' || $campos['desconto_incondicionado'] !== '') {
                $this->linha($pdf, $fonte, $y, [
                    ['Benefício Municipal', $campos['beneficio_municipal']],
                    ['Cálculo do BM', $campos['calculo_beneficio']],
                    ['Total de Ajustes (Deduções/Reduções)', $campos['deducoes_iss']],
                    ['Desconto Incondicionado', $campos['desconto_incondicionado']],
                ]);
            }
            $this->linha($pdf, $fonte, $y, [
                ['BC ISSQN', $campos['base_iss']],
                ['Alíquota Aplicada', $campos['aliquota_iss']],
                ['Retenção do ISSQN', $campos['retencao_iss']],
                ['ISSQN Apurado', $campos['valor_iss']],
            ]);
        }

        $this->linha($pdf, $fonte, $y, [
            ['TRIBUTAÇÃO FEDERAL (EXCETO CBS)'],
            ['IRRF', $campos['irrf']],
            ['Contribuição Previdenciária - Retida', $campos['previdencia_retida']],
            ['Contribuições Sociais - Retidas', $campos['contribuicoes_retidas']],
        ]);
        if ($campos['linha_pis_cofins']) {
            $this->linha($pdf, $fonte, $y, [
                ['PIS - Débito Apuração Própria', $campos['pis_proprio']],
                ['COFINS - Débito Apuração Própria', $campos['cofins_proprio']],
                ['Descrição Contrib. Sociais - Retidas', $campos['descricao_retencao_federal'], 2],
            ]);
        }

        $this->linha($pdf, $fonte, $y, [
            ['TRIBUTAÇÃO IBS / CBS'],
            ['CST / cClassTrib', $campos['ibscbs_cst_classtrib']],
            ['Indicador de Operação / Código IBGE Incidência / Município Incidência / Sigla UF', $campos['ibscbs_indicador_operacao'], 2],
        ]);
        $this->linha($pdf, $fonte, $y, [
            ['Ajustes da Base de Cálculo', $campos['ibscbs_ajustes']],
            ['Base de Cálculo Após Ajustes', $campos['ibscbs_base']],
            ['Red. Alíquota IBS / Red. Alíquota CBS', $campos['ibscbs_reducoes_aliquota']],
            ['Alíquota - IBS UF / IBS Mun', $campos['ibs_aliquotas']],
        ]);
        $this->linha($pdf, $fonte, $y, [
            ['Alíq. Efetiva Municipal - IBS', $campos['ibs_aliquota_efetiva_municipal']],
            ['Valor Apurado Municipal - IBS', $campos['ibs_valor_municipal']],
            ['Alíq. Efetiva Estadual - IBS', $campos['ibs_aliquota_efetiva_estadual']],
            ['Valor Apurado Estadual - IBS', $campos['ibs_valor_estadual']],
        ]);
        $this->linha($pdf, $fonte, $y, [
            ['Valor Total Apurado - IBS', $campos['ibs_valor']],
            ['Alíquota - CBS', $campos['cbs_aliquota']],
            ['Alíquota Efetiva - CBS', $campos['cbs_aliquota_efetiva']],
            ['Valor Total Apurado - CBS', $campos['cbs_valor']],
        ]);
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function desenharTotais(FPDF $pdf, string $fonte, float &$y, array $campos): void
    {
        if ($campos['optante_sn'] || $campos['receita_sn'] !== '') {
            $this->linha($pdf, $fonte, $y, [
                ['SIMPLES NACIONAL'], ['Receita Bruta no Simples Nacional', $campos['receita_sn'], 3],
            ]);
            if ($campos['aliquota_ibs_sn'] !== '' || $campos['valor_ibs_sn'] !== '' || $campos['aliquota_cbs_sn'] !== '' || $campos['valor_cbs_sn'] !== '') {
                $this->linha($pdf, $fonte, $y, [
                    ['Alíq. Total do IBS no Simples Nacional', $campos['aliquota_ibs_sn']],
                    ['Valor Apurado do IBS no Simples Nacional', $campos['valor_ibs_sn']],
                    ['Alíq. da CBS no Simples Nacional', $campos['aliquota_cbs_sn']],
                    ['Valor Apurado da CBS no Simples Nacional', $campos['valor_cbs_sn']],
                ]);
            }
        }
        $this->linha($pdf, $fonte, $y, [
            ['VALOR TOTAL DA NFS-E'],
            [$campos['especial'] ? 'Valor da Operação / Fornecimento' : 'Valor da Operação / Serviço', $campos['valor_servico']],
            ['Desconto Incondicionado', $campos['desconto_incondicionado']],
            ['Desconto Condicionado', $campos['desconto_condicionado']],
        ]);
        $this->linha($pdf, $fonte, $y, [
            [$campos['especial'] ? 'Total das Retenções Federais' : 'Total das Retenções (ISSQN / Federais)', $campos['total_retencoes']],
            ['VALOR LÍQUIDO DA NFS-e', $campos['valor_liquido']],
            ['Total do IBS/CBS', $campos['ibscbs_total']],
            ['VALOR LÍQUIDO DA NFS-e + IBS/CBS', $campos['valor_liquido_com_ibscbs'], 1, true],
        ]);
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function desenharRodape(FPDF $pdf, string $fonte, float $y, array $campos): void
    {
        $this->titulo($pdf, $y, 'INFORMAÇÕES COMPLEMENTARES');
        $y += 0.4;
        $altura = $this->multilinha($pdf, $fonte, $y, self::INICIO_CANHOTO - $y - 4, $campos['informacoes_complementares']);
        $this->textoEm($pdf, $fonte, '', 7, 3, $y + $altura, 204, 3.3, $campos['totais_aproximados']);

        $y = self::INICIO_CANHOTO;
        $pdf->Rect(self::MARGEM, $y, self::LARGURA, self::ALTURA_LINHA);
        $pdf->Line(self::MARGEM + self::COLUNA, $y, self::MARGEM + self::COLUNA, $y + self::ALTURA_LINHA);
        $pdf->Line(self::MARGEM + 2 * self::COLUNA, $y, self::MARGEM + 2 * self::COLUNA, $y + self::ALTURA_LINHA);
        $this->linha($pdf, $fonte, $y, [
            ['DATA CIENTIFICAÇÃO', ' '],
            ['IDENTIFICAÇÃO E ASSINATURA', ' '],
            ['Nº NFS-e / CHAVE NFS-e', ($campos['numero_nfse'] ?: '-').' / '.($campos['chave_acesso'] ?: '-'), 2],
        ]);
    }

    private function titulo(FPDF $pdf, float &$y, string $titulo): void
    {
        $this->sombrear($pdf, self::MARGEM, $y, self::LARGURA, self::ALTURA_AVISO);
        $this->divisoria($pdf, $y);
        $this->textoEm($pdf, 'Arial', 'B', 7, 3, $y, 204, self::ALTURA_AVISO, $titulo);
        $y += self::ALTURA_AVISO;
    }

    /**
     * @param  list<array{0: string, 1?: ?string, 2?: int, 3?: bool}>  $campos
     */
    private function linha(FPDF $pdf, string $fonte, float &$y, array $campos, int $tamanhoRotulo = 6): void
    {
        $x = self::MARGEM;

        foreach ($campos as $campo) {
            $rotulo = $campo[0];
            $valor = $campo[1] ?? '';
            $largura = self::COLUNA * ($campo[2] ?? 1);
            $titulo = count($campo) === 1 && $rotulo !== '';

            if ($titulo || ($campo[3] ?? false)) {
                $this->sombrear($pdf, $x, $y, $largura, self::ALTURA_LINHA);
            }

            if ($rotulo !== '') {
                $this->textoEm($pdf, 'Arial', 'B', $titulo ? 7 : $tamanhoRotulo, $x + 0.8, $y + 0.15, $largura - 1.6, 2.9, $rotulo);
            }

            if (! $titulo && $rotulo !== '') {
                $this->textoEm($pdf, $fonte, '', 7, $x + 0.8, $y + 3.1, $largura - 1.6, 3.1, $valor === '' ? '-' : $valor);
            }

            $x += $largura;
        }

        if (count($campos[0]) === 1) {
            $this->divisoria($pdf, $y);
        }

        $y += self::ALTURA_LINHA;
    }

    private function sombrear(FPDF $pdf, float $x, float $y, float $largura, float $altura): void
    {
        $pdf->SetFillColor(242);
        $pdf->Rect($x, $y, $largura, $altura, 'F');
    }

    private function divisoria(FPDF $pdf, float $y): void
    {
        $pdf->Line(self::MARGEM, $y, self::MARGEM + self::LARGURA, $y);
    }

    private function textoEm(
        FPDF $pdf,
        string $fonte,
        string $estilo,
        float $tamanho,
        float $x,
        float $y,
        float $largura,
        float $altura,
        string $texto,
        string $alinhamento = 'L',
    ): void {
        $pdf->SetFont($fonte, $estilo, $tamanho);
        $this->celula($pdf, $x, $y, $largura, $altura, $this->limitar($pdf, $this->texto($texto), $largura - 2), $alinhamento);
    }

    private function celula(FPDF $pdf, float $x, float $y, float $largura, float $altura, string $texto, string $alinhamento = 'L'): void
    {
        $pdf->SetXY($x, $y);
        $pdf->Cell($largura, $altura, $texto, 0, 0, $alinhamento);
    }

    private function multilinha(FPDF $pdf, string $fonte, float $y, float $altura, string $texto): float
    {
        if ($texto === '') {
            return 0;
        }

        $pdf->SetFont($fonte, '', 7);
        $largura = self::LARGURA - 4;
        $alturaLinha = 3.1;
        $maximo = (int) floor($altura / $alturaLinha);
        if ($maximo < 1) {
            return 0;
        }
        $linhas = [];

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $this->texto($texto))) as $paragrafo) {
            $linha = '';
            foreach (preg_split('/[ \t]+/', trim($paragrafo), -1, PREG_SPLIT_NO_EMPTY) as $palavra) {
                $candidata = $linha === '' ? $palavra : $linha.' '.$palavra;
                if ($linha !== '' && $pdf->GetStringWidth($candidata) > $largura) {
                    $linhas[] = $linha;
                    $candidata = $palavra;
                }
                $linha = $this->limitar($pdf, $candidata, $largura);
            }
            $linhas[] = $linha;
            if (count($linhas) > $maximo) {
                break;
            }
        }

        if (count($linhas) > $maximo) {
            $linhas = array_slice($linhas, 0, $maximo);
            $linhas[$maximo - 1] = $this->limitar($pdf, rtrim($linhas[$maximo - 1], '.').'...', $largura);
        }

        foreach ($linhas as $indice => $linha) {
            $this->celula($pdf, 3, $y + $indice * $alturaLinha, $largura + 2, $alturaLinha, $linha);
        }

        return count($linhas) * $alturaLinha;
    }

    private function limitar(FPDF $pdf, string $texto, float $largura): string
    {
        if ($pdf->GetStringWidth($texto) <= $largura) {
            return $texto;
        }

        $sufixo = '...';
        $largura -= $pdf->GetStringWidth($sufixo);

        while ($texto !== '' && $pdf->GetStringWidth($texto) > $largura) {
            $texto = substr($texto, 0, -1);
        }

        return rtrim($texto).$sufixo;
    }

    private function renderizarQrCode(FPDF $pdf, string $payload, float $x, float $y, float $tamanho): void
    {
        $matriz = Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modulos = $matriz->getWidth();
        $modulo = $tamanho / $modulos;

        $pdf->SetFillColor(0);

        for ($linha = 0; $linha < $modulos; $linha++) {
            for ($coluna = 0; $coluna < $modulos; $coluna++) {
                if ($matriz->get($coluna, $linha) === 1) {
                    $pdf->Rect(
                        $x + $coluna * $modulo,
                        $y + $linha * $modulo,
                        $modulo,
                        $modulo,
                        'F',
                    );
                }
            }
        }
    }

    private function texto(string $valor): string
    {
        return (string) iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $valor);
    }
}
