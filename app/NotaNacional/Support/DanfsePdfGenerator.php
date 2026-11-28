<?php

namespace App\NotaNacional\Support;

use App\Models\Cedente;
use App\Models\Nfse;
use App\NotaNacional\DTO\DanfseData;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use FPDF;
use Illuminate\Support\Str;

class DanfsePdfGenerator
{
    public function __construct(
        private readonly DanfseDataFactory $factory,
    ) {}

    /**
     * Gera o DANFSe de uma NFS-e emitida. Assinatura preservada (D8) — apenas delega ao
     * fluxo baseado em DTO, sem alterar o resultado.
     */
    public function generate(Nfse $nfse): string
    {
        return $this->generateFromData($this->factory->fromNfse($nfse));
    }

    /**
     * Gera o DANFSe a partir do DTO (emitida ou recebida via NSU). Desenha a tarja quando a
     * nota não está normal (cancelada/substituída/bloqueada).
     */
    public function generateFromData(DanfseData $dados): string
    {
        $campos = $dados->campos;

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCompression(false);
        $pdf->SetTitle('DANFSe '.($campos['numero_nfse'] ?? '-'), true);
        $pdf->SetAuthor((string) (Cedente::nomeVisivel() ?? ''), true);
        $pdf->AddPage();

        $this->desenharCabecalho($pdf, $campos);
        $this->desenharPrestador($pdf, $campos);
        $this->desenharTomador($pdf, $campos);
        $this->desenharServico($pdf, $campos);
        $this->desenharValores($pdf, $campos);
        $this->desenharRodape($pdf, $campos);

        if ($dados->cancelada) {
            $this->desenharTarja($pdf, $dados->textoTarja ?? 'CANCELADA');
        }

        return $pdf->Output('S');
    }

    /**
     * Tarja em faixa horizontal central (FPDF puro, sem rotação — abordagem robusta do doc 05 §2).
     */
    private function desenharTarja(FPDF $pdf, string $texto): void
    {
        $pdf->SetLineWidth(0.8);
        $pdf->SetDrawColor(220, 38, 38);
        $pdf->Rect(12, 132, 186, 32);

        $pdf->SetFont('Arial', 'B', 44);
        $pdf->SetTextColor(220, 38, 38);
        $pdf->SetXY(12, 140);
        $pdf->Cell(186, 16, $this->texto($texto), 0, 0, 'C');

        // Restaura estado padrão do formulário.
        $pdf->SetLineWidth(0.18);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetTextColor(0, 0, 0);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharCabecalho(FPDF $pdf, array $dados): void
    {
        $this->prepararFormulario($pdf);

        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(5, 7, 200, 18, 'DF');

        // Sem divisorias verticais, como no DANFSe original: as tres colunas do cabecalho se
        // separam pelo espaco, nao por linha.
        $this->desenharLogoNfse($pdf, 7, 8);

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetXY(68, 10.5);
        $pdf->Cell(62, 4.5, $this->texto('DANFSe v2.0'), 0, 2, 'C');
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell(62, 4.5, $this->texto('Documento Auxiliar da NFS-e'), 0, 2, 'C');

        if ($dados['ambiente'] !== 'Produção') {
            $pdf->SetFont('Arial', 'B', 5.5);
            $pdf->Cell(62, 3, $this->texto('NFS-e SEM VALIDADE JURÍDICA'), 0, 0, 'C');
        }

        // Com o logotipo do municipio no lugar, ele fala por si — o brasao ja traz o nome da
        // prefeitura e o orgao. O bloco de texto so entra como FALLBACK, para a nota nao ficar
        // sem identificacao de municipio em quem ainda nao subiu a imagem.
        $temBrasao = $this->renderizarImagemPublica(
            $pdf,
            $this->candidatosBrasaoMunicipio($dados['prestador_municipio_uf'] ?? ''),
            133,
            8,
            70,
            16,
        );

        if (! $temBrasao) {
            $pdf->SetFont('Arial', 'B', 5.5);
            $pdf->SetXY(133, 10);
            $pdf->Cell(70, 3, $this->texto('Município: '.($dados['prestador_municipio_uf'] ?: '-')), 0, 2);
            $pdf->Cell(70, 3, $this->texto('Ambiente Gerador: Nacional'), 0, 2);
            $pdf->Cell(70, 3, $this->texto('Tipo de Ambiente: '.$dados['ambiente']), 0, 2);
        }

        $this->campoIdentificacao($pdf, 5, 25, 158, 10, 'CHAVE DE ACESSO DA NFS-E', $dados['chave_acesso'], 7);
        $this->campoIdentificacao($pdf, 5, 35, 52, 10, 'NÚMERO DA NFS-E', $dados['numero_nfse']);
        $this->campoIdentificacao($pdf, 57, 35, 53, 10, 'COMPETÊNCIA DA NFS-E', $dados['competencia']);
        $this->campoIdentificacao($pdf, 110, 35, 53, 10, 'DATA E HORA DA EMISSÃO DA NFS-E', $dados['data_emissao']);
        $this->campoIdentificacao($pdf, 5, 45, 52, 10, 'NÚMERO DA DPS', $dados['numero_dps']);
        $this->campoIdentificacao($pdf, 57, 45, 53, 10, 'SÉRIE DA DPS', $dados['serie_dps']);
        $this->campoIdentificacao($pdf, 110, 45, 53, 10, 'DATA E HORA DA EMISSÃO DA DPS', $dados['data_dps']);
        $this->campoIdentificacao($pdf, 5, 55, 52, 9, 'EMITENTE DA NFS-E', 'Prestador do Serviço', 6.2, true);
        $this->campoIdentificacao($pdf, 57, 55, 53, 9, 'SITUAÇÃO DA NFS-E', $dados['status'], 6.2);
        $this->campoIdentificacao($pdf, 110, 55, 53, 9, 'FINALIDADE', $dados['finalidade'], 6.2);

        $pdf->Rect(163, 25, 42, 39);
        $this->renderizarQrCode($pdf, (string) $dados['url_consulta'], 172, 27, 23);
        $this->escreverMultilinhaArea(
            $pdf,
            166,
            51.5,
            36,
            'A autenticidade desta NFS-e pode ser verificada pela leitura deste código QR ou pela consulta da chave de acesso no portal nacional da NFS-e',
            'Arial',
            'B',
            4.4,
            2.1,
            6
        );
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharPrestador(FPDF $pdf, array $dados): void
    {
        $y = 64;
        $this->tituloSecao($pdf, $y, 'PRESTADOR / FORNECEDOR');
        $this->campoGrade($pdf, 5, $y + 5, 51, 9, 'CNPJ / CPF / NIF', $dados['prestador_documento'], true);
        $this->campoGrade($pdf, 56, $y + 5, 55, 9, 'Indicador Municipal (Inscrição)', $dados['prestador_im']);
        $this->campoGrade($pdf, 111, $y + 5, 47, 9, 'Telefone', $dados['prestador_telefone']);
        $this->campoGrade($pdf, 158, $y + 5, 47, 9, 'Código IBGE / CEP', $dados['prestador_codigo_cep']);
        $this->campoGrade($pdf, 5, $y + 14, 111, 9, 'Nome / Nome Empresarial', $dados['prestador_nome']);
        $this->campoGrade($pdf, 116, $y + 14, 42, 9, 'Município / Sigla UF', $dados['prestador_municipio_uf']);
        $this->campoGrade($pdf, 158, $y + 14, 47, 9, 'E-mail', $dados['prestador_email']);
        $this->campoGrade($pdf, 5, $y + 23, 200, 10, 'Endereço', $dados['prestador_endereco']);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharTomador(FPDF $pdf, array $dados): void
    {
        $y = 98;
        $this->tituloSecao($pdf, $y, 'TOMADOR / ADQUIRENTE');
        $this->campoGrade($pdf, 5, $y + 5, 51, 9, 'CNPJ / CPF / NIF', $dados['tomador_documento'], true);
        $this->campoGrade($pdf, 56, $y + 5, 55, 9, 'Indicador Municipal (Inscrição)', $dados['tomador_im']);
        $this->campoGrade($pdf, 111, $y + 5, 47, 9, 'Telefone', $dados['tomador_telefone']);
        $this->campoGrade($pdf, 158, $y + 5, 47, 9, 'Código IBGE / CEP', $dados['tomador_codigo_cep']);
        $this->campoGrade($pdf, 5, $y + 14, 111, 9, 'Nome / Nome Empresarial', $dados['tomador_nome']);
        $this->campoGrade($pdf, 116, $y + 14, 42, 9, 'Município / Sigla UF', $dados['tomador_municipio_uf']);
        $this->campoGrade($pdf, 158, $y + 14, 47, 9, 'E-mail', $dados['tomador_email']);
        $this->campoGrade($pdf, 5, $y + 23, 200, 10, 'Endereço', $dados['tomador_endereco']);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharServico(FPDF $pdf, array $dados): void
    {
        $y = 132;
        $this->tituloSecao($pdf, $y, 'SERVIÇO PRESTADO');
        $this->campoGrade($pdf, 5, $y + 5, 55, 10, 'Código de Tributação Nacional / Municipal', $this->codigoComposto($dados));
        $this->campoGrade($pdf, 60, $y + 5, 45, 10, 'Código da NBS', $dados['codigo_nbs']);
        $this->campoGrade($pdf, 105, $y + 5, 100, 10, 'Local da Prestação / Sigla UF / País', $dados['local_prestacao']);
        $this->campoMultilinha($pdf, 5, $y + 15, 200, 40, 'Descrição do Serviço', (string) $dados['descricao_servico'], 6.4, 3.1, 10);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharValores(FPDF $pdf, array $dados): void
    {
        $this->desenharTributacaoMunicipal($pdf, $dados);
        $this->desenharTributacaoFederal($pdf, $dados);

        $y = 247;
        $this->tituloSecao($pdf, $y, 'VALOR TOTAL DA NFS-E');
        $this->campoGrade($pdf, 5, $y + 5, 50, 12, 'VALOR DA OPERAÇÃO / SERVIÇO', $dados['valor_servico']);
        $this->campoGrade($pdf, 55, $y + 5, 38, 12, 'Desconto Incondicionado', 'R$ 0,00');
        $this->campoGrade($pdf, 93, $y + 5, 38, 12, 'Desconto Condicionado', 'R$ 0,00');
        $this->campoGrade($pdf, 131, $y + 5, 37, 12, 'Total das Retenções (ISSQN / Federais)', $this->somarRetencoes($dados));
        $this->campoGrade($pdf, 168, $y + 5, 37, 12, 'VALOR LÍQUIDO DA NFS-e', $dados['valor_liquido'], true);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharRodape(FPDF $pdf, array $dados): void
    {
        $y = 264;
        $this->tituloSecao($pdf, $y, 'INFORMAÇÕES COMPLEMENTARES');
        $pdf->Rect(5, $y + 5, 200, 16);
        $this->escreverMultilinhaArea(
            $pdf,
            8,
            $y + 7,
            194,
            'Documento auxiliar gerado localmente a partir da NFS-e autorizada. Consulte a autenticidade no Portal Nacional da NFS-e (www.nfse.gov.br). Totais aproximados dos tributos cf. Lei nº 12.741/2012: Federais: R$ 0,00; Estaduais: R$ 0,00; Municipais: R$ 0,00.',
            'Arial',
            '',
            5.3,
            2.8,
            6
        );

        $this->campoGrade($pdf, 5, 285, 50, 10, 'DATA CIENTIFICAÇÃO:', '');
        $this->campoGrade($pdf, 55, 285, 52, 10, 'IDENTIFICAÇÃO E ASSINATURA', '');
        $this->campoGrade($pdf, 107, 285, 98, 10, 'Nº NFS-e / CHAVE NFS-e', $dados['numero_nfse'].' / '.$dados['chave_acesso'], false, 5.4);
    }

    private function prepararFormulario(FPDF $pdf): void
    {
        $pdf->SetMargins(5, 5, 5);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetLineWidth(0.35);
        $pdf->Rect(5, 7, 200, 288);
        $pdf->SetLineWidth(0.18);
    }

    private function desenharLogoNfse(FPDF $pdf, float $x, float $y): void
    {
        // Area cheia da coluna esquerda: o logotipo oficial e largo e ficava miudo em 35mm.
        if ($this->renderizarImagemPublica($pdf, $this->candidatosLogoNfse(), $x, $y, 58, 16)) {
            return;
        }

        $y += 3;

        $pdf->SetFont('Arial', 'B', 20);
        $pdf->SetTextColor(91, 145, 93);
        $pdf->SetXY($x, $y);
        $pdf->Cell(18, 8, $this->texto('NFS'), 0, 0);
        $pdf->SetTextColor(63, 84, 146);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetXY($x + 24, $y + 3);
        $pdf->Cell(5, 5, $this->texto('e'), 0, 0);
        $pdf->SetTextColor(90, 90, 90);
        $pdf->SetFont('Arial', '', 5.8);
        $pdf->SetXY($x + 30, $y + 1.5);
        $pdf->Cell(18, 3, $this->texto('Nota Fiscal de'), 0, 2);
        $pdf->Cell(18, 3, $this->texto('Serviço Eletrônica'), 0, 0);
        $pdf->SetTextColor(0, 0, 0);
    }

    /**
     * Nomes de arquivo aceitos para o logotipo da NFS-e.
     *
     * Mais de um nome porque o arquivo chega batizado de jeitos diferentes conforme a origem
     * do download — nao vale exigir um nome exato e deixar o documento com o desenho de
     * fallback so por causa disso.
     *
     * @return array<int, string>
     */
    private function candidatosLogoNfse(): array
    {
        $candidatos = [];

        foreach (['nfse', 'logonfse', 'logo-nfse', 'logo_nfse'] as $nome) {
            foreach (['png', 'jpg', 'jpeg'] as $extensao) {
                $candidatos[] = "{$nome}.{$extensao}";
            }
        }

        return $candidatos;
    }

    /**
     * Nomes de arquivo procurados para o brasão do município, do mais especifico ao legado.
     *
     * Deriva da cidade do prestador ("Rio de Janeiro / RJ" -> rio-de-janeiro), entao um cliente
     * de outro municipio so precisa POR O ARQUIVO — nao depende de alterar o codigo, como
     * acontecia com o `riodejaneiro.png` cravado aqui.
     *
     * @return array<int, string>
     */
    private function candidatosBrasaoMunicipio(string $municipioUf): array
    {
        $cidade = trim(explode('/', $municipioUf)[0] ?? '');
        $slug = Str::slug($cidade);
        $semSeparador = str_replace('-', '', $slug);

        $candidatos = [];

        foreach (array_filter([$slug, $semSeparador]) as $nome) {
            foreach (['png', 'jpg', 'jpeg'] as $extensao) {
                $candidatos[] = "municipios/{$nome}.{$extensao}";
                $candidatos[] = "{$nome}.{$extensao}";
            }
        }

        // Nome usado antes desta mudanca, na raiz do storage: quem ja tinha o arquivo no
        // lugar nao perde o brasao.
        //
        // Restrito ao proprio municipio de propósito. Solto, o candidato entrava na lista de
        // QUALQUER cidade, e uma instalacao que ainda tivesse o arquivo legado estamparia o
        // brasao do Rio de Janeiro na nota de um prestador de outro municipio — silenciosamente,
        // porque o desenho ocupa o lugar do texto que identificaria a cidade certa.
        if ($slug === 'rio-de-janeiro') {
            $candidatos[] = 'riodejaneiro.png';
        }

        return array_values(array_unique($candidatos));
    }

    /**
     * @param  string|array<int, string>  $arquivo  Nome ou lista de candidatos, na ordem de busca.
     */
    private function renderizarImagemPublica(
        FPDF $pdf,
        string|array $arquivo,
        float $x,
        float $y,
        float $maxWidth,
        float $maxHeight
    ): bool {
        $path = null;

        foreach ((array) $arquivo as $candidato) {
            $caminho = storage_path('app/public/'.$candidato);

            if (is_file($caminho)) {
                $path = $caminho;

                break;
            }
        }

        if ($path === null) {
            return false;
        }

        $dimensoes = getimagesize($path);

        if ($dimensoes === false || $dimensoes[0] <= 0 || $dimensoes[1] <= 0) {
            return false;
        }

        $scale = min($maxWidth / $dimensoes[0], $maxHeight / $dimensoes[1]);
        $width = $dimensoes[0] * $scale;
        $height = $dimensoes[1] * $scale;
        $drawX = $x + (($maxWidth - $width) / 2);
        $drawY = $y + (($maxHeight - $height) / 2);

        try {
            $pdf->Image($path, $drawX, $drawY, $width, $height);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function tituloSecao(FPDF $pdf, float $y, string $titulo): void
    {
        $pdf->SetFillColor(242, 242, 242);
        $pdf->Rect(5, $y, 200, 5, 'DF');
        $pdf->SetFont('Arial', 'B', 6.2);
        $pdf->SetXY(7, $y + 1.1);
        $pdf->Cell(196, 3, $this->texto($titulo), 0, 0);
    }

    private function campoIdentificacao(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        float $height,
        string $label,
        mixed $valor,
        float $valueSize = 6.5,
        bool $fill = false
    ): void {
        $this->campoGrade($pdf, $x, $y, $width, $height, $label, $valor, $fill, $valueSize);
    }

    private function campoGrade(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        float $height,
        string $label,
        mixed $valor,
        bool $fill = false,
        float $valueSize = 6.2
    ): void {
        if ($fill) {
            $pdf->SetFillColor(242, 242, 242);
            $pdf->Rect($x, $y, $width, $height, 'DF');
        } else {
            $pdf->Rect($x, $y, $width, $height);
        }

        $pdf->SetFont('Arial', 'B', 4.9);
        $pdf->SetXY($x + 1.2, $y + 1);
        $pdf->Cell($width - 2.4, 2.4, $this->texto($label), 0, 1);
        $this->escreverCampo($pdf, $x + 1.2, $y + 4.7, $width - 2.4, $valor, 'Arial', '', $valueSize, 3);
    }

    private function campoMultilinha(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        float $height,
        string $label,
        string $valor,
        float $valueSize = 6,
        float $lineHeight = 2.8,
        int $maxLines = 8
    ): void {
        $pdf->Rect($x, $y, $width, $height);
        $pdf->SetFont('Arial', 'B', 4.9);
        $pdf->SetXY($x + 1.2, $y + 1);
        $pdf->Cell($width - 2.4, 2.4, $this->texto($label), 0, 1);
        $this->escreverMultilinhaArea($pdf, $x + 1.2, $y + 5, $width - 2.4, $valor, 'Arial', '', $valueSize, $lineHeight, $maxLines);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharTributacaoMunicipal(FPDF $pdf, array $dados): void
    {
        $y = 187;
        $this->tituloSecao($pdf, $y, 'TRIBUTAÇÃO MUNICIPAL (ISSQN)');
        $this->campoGrade($pdf, 5, $y + 5, 50, 9, 'Tipo de Tributação do ISSQN', '-');
        $this->campoGrade($pdf, 55, $y + 5, 65, 9, 'Município / Sigla UF / País de Incidência do ISSQN', $dados['local_prestacao']);
        $this->campoGrade($pdf, 120, $y + 5, 45, 9, 'Retenção do ISSQN', $dados['iss_retido']);
        $this->campoGrade($pdf, 165, $y + 5, 40, 9, 'ISSQN Apurado', $dados['valor_iss']);
        $this->campoGrade($pdf, 5, $y + 14, 40, 9, 'BC ISSQN', $dados['valor_servico']);
        $this->campoGrade($pdf, 45, $y + 14, 35, 9, 'Alíquota Aplicada', '-');
        $this->campoGrade($pdf, 80, $y + 14, 45, 9, 'Total Deduções/Reduções', 'R$ 0,00');
        $this->campoGrade($pdf, 125, $y + 14, 40, 9, 'Desconto Incondicionado', 'R$ 0,00');
        $this->campoGrade($pdf, 165, $y + 14, 40, 9, 'Benefício Municipal', '-');
        $this->campoGrade($pdf, 5, $y + 23, 200, 9, 'Regime Especial / Imunidade / Suspensão / Processo', '-');
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function desenharTributacaoFederal(FPDF $pdf, array $dados): void
    {
        $y = 220;
        $this->tituloSecao($pdf, $y, 'TRIBUTAÇÃO FEDERAL (EXCETO CBS)');
        $this->campoGrade($pdf, 5, $y + 5, 34, 9, 'IRRF', 'R$ 0,00');
        $this->campoGrade($pdf, 39, $y + 5, 48, 9, 'Contribuição Previdenciária - Retida', 'R$ 0,00');
        $this->campoGrade($pdf, 87, $y + 5, 49, 9, 'Contribuições Sociais - Retidas', $this->somarFederais($dados));
        $this->campoGrade($pdf, 136, $y + 5, 34, 9, 'PIS', $dados['valor_pis']);
        $this->campoGrade($pdf, 170, $y + 5, 35, 9, 'COFINS', $dados['valor_cofins']);

        $this->tituloSecao($pdf, $y + 14, 'TRIBUTAÇÃO IBS / CBS');
        $this->campoGrade($pdf, 5, $y + 19, 50, 9, 'CST / cClassTrib', $dados['ibscbs_cst_classtrib'] ?? '-');
        $this->campoGrade($pdf, 55, $y + 19, 75, 9, 'Indicador de Operação / Município Incidência / Sigla UF', $dados['ibscbs_indicador_operacao'] ?? '-');
        $this->campoGrade($pdf, 130, $y + 19, 38, 9, 'Valor Total Apurado - IBS', $dados['ibscbs_valor_ibs'] ?? '-');
        $this->campoGrade($pdf, 168, $y + 19, 37, 9, 'Valor Total Apurado - CBS', $dados['ibscbs_valor_cbs'] ?? '-');
    }

    private function campo(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        string $label,
        mixed $valor,
        float $height = 14,
        int $valueSize = 9
    ): void {
        $pdf->Rect($x, $y, $width, $height);
        $pdf->SetFont('Arial', 'B', 6);
        $pdf->SetXY($x + 1.5, $y + 1.5);
        $pdf->Cell($width - 3, 3, $this->texto($label), 0, 1);
        $this->escreverCampo($pdf, $x + 1.5, $y + 6, $width - 3, $valor, 'Arial', '', $valueSize, 4);
    }

    private function renderizarQrCode(FPDF $pdf, string $payload, float $x, float $y, float $size): void
    {
        if (trim($payload) === '') {
            return;
        }

        $qrCode = Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8');
        $matrix = $qrCode->getMatrix();
        $matrixSize = $matrix->getWidth();
        $quietZone = 4;
        $moduleSize = $size / ($matrixSize + ($quietZone * 2));

        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect($x, $y, $size, $size, 'F');
        $pdf->SetFillColor(0, 0, 0);

        for ($row = 0; $row < $matrixSize; $row++) {
            for ($col = 0; $col < $matrixSize; $col++) {
                if ($matrix->get($col, $row) !== 1) {
                    continue;
                }

                $pdf->Rect(
                    $x + (($col + $quietZone) * $moduleSize),
                    $y + (($row + $quietZone) * $moduleSize),
                    $moduleSize,
                    $moduleSize,
                    'F'
                );
            }
        }
    }

    private function escreverCampo(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        mixed $valor,
        string $font = 'Arial',
        string $style = '',
        float $size = 9,
        float $height = 4,
        string $align = 'L'
    ): void {
        $pdf->SetFont($font, $style, $size);
        $pdf->SetXY($x, $y);
        $pdf->Cell($width, $height, $this->texto($this->limitarPorLargura($pdf, (string) $valor, $width)), 0, 0, $align);
    }

    private function escreverMultilinhaArea(
        FPDF $pdf,
        float $x,
        float $y,
        float $width,
        string $valor,
        string $font = 'Arial',
        string $style = '',
        float $size = 8,
        float $lineHeight = 4,
        int $maxLines = 5
    ): void {
        $pdf->SetFont($font, $style, $size);

        foreach ($this->quebrarLinhasPorLargura($pdf, $valor, $width, $maxLines) as $index => $linha) {
            $pdf->SetXY($x, $y + ($index * $lineHeight));
            $pdf->Cell($width, $lineHeight, $this->texto($linha), 0, 0, 'L');
        }
    }

    /**
     * @return array<int, string>
     */
    private function quebrarLinhasPorLargura(FPDF $pdf, string $texto, float $width, int $maxLines): array
    {
        $linhas = [];
        $paragrafos = preg_split('/\R+/', trim($texto)) ?: [];

        foreach ($paragrafos as $paragrafo) {
            $palavras = preg_split('/\s+/', trim($paragrafo)) ?: [];
            $linha = '';

            foreach ($palavras as $palavra) {
                $candidata = trim($linha.' '.$palavra);

                if ($linha !== '' && $this->larguraTexto($pdf, $candidata) > $width) {
                    $linhas[] = $this->limitarPorLargura($pdf, $linha, $width);
                    $linha = $palavra;
                } else {
                    $linha = $candidata;
                }

                if (count($linhas) >= $maxLines) {
                    return $linhas;
                }
            }

            if ($linha !== '') {
                $linhas[] = $this->limitarPorLargura($pdf, $linha, $width);
            }

            if (count($linhas) >= $maxLines) {
                return array_slice($linhas, 0, $maxLines);
            }
        }

        return array_slice($linhas, 0, $maxLines);
    }

    private function limitarPorLargura(FPDF $pdf, string $valor, float $width): string
    {
        $valor = trim($valor);

        while ($valor !== '' && $this->larguraTexto($pdf, $valor) > $width) {
            $valor = mb_substr($valor, 0, -1);
        }

        return $valor;
    }

    private function larguraTexto(FPDF $pdf, string $valor): float
    {
        return $pdf->GetStringWidth($this->texto($valor));
    }

    private function dinheiro(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function codigoComposto(array $dados): string
    {
        $codigo = collect([
            $dados['codigo_tributacao_nacional'] ?: null,
            $dados['codigo_tributacao_municipal'] ?: null,
        ])->filter(fn (mixed $valor): bool => trim((string) $valor) !== '')->implode(' / ');

        return $codigo !== '' ? $codigo : '-';
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function somarFederais(array $dados): string
    {
        return $this->dinheiro(
            $this->valorMonetario($dados['valor_pis'])
            + $this->valorMonetario($dados['valor_cofins'])
            + $this->valorMonetario($dados['valor_csll'])
        );
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function somarRetencoes(array $dados): string
    {
        $iss = $dados['iss_retido'] === 'Sim' ? $this->valorMonetario($dados['valor_iss']) : 0.0;

        return $this->dinheiro($iss + $this->valorMonetario($this->somarFederais($dados)));
    }

    private function valorMonetario(mixed $valor): float
    {
        $normalizado = str_replace(['R$', '.', ' '], '', (string) $valor);
        $normalizado = str_replace(',', '.', $normalizado);

        return (float) $normalizado;
    }

    private function texto(mixed $valor): string
    {
        return iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', (string) $valor) ?: '';
    }
}
