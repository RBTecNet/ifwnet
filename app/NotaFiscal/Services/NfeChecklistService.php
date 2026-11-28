<?php

namespace App\NotaFiscal\Services;

use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\NfeConfiguracao;
use App\Models\NfeNaturezaOperacao;
use App\Models\Produto;
use App\NotaFiscal\DTO\PendenciaCadastro;
use App\NotaFiscal\Support\CodigoTributarioIcms;

/**
 * Confere, ANTES de transmitir, se tudo que a nota exige ja esta cadastrado.
 *
 * Este servico existe para que o cadastro continue solto (quem so emite nota de servico nao e
 * obrigado a nada) e a cobranca aconteca so no momento certo: a hora de emitir a nota de venda.
 *
 * Toda mensagem daqui vai direto para a tela, entao ela e escrita para o usuario, nao para o
 * programador — nada de "indIEDest ausente".
 */
class NfeChecklistService
{
    public function __construct(private readonly MunicipioIbgeValidator $municipios) {}

    /**
     * Pendencias do emitente e da configuracao da nota de venda.
     *
     * @return array<int, PendenciaCadastro>
     */
    public function doCedente(Cedente $cedente): array
    {
        $pendencias = [];
        $nome = $cedente->razao_social;

        $configuracao = $cedente->configuracaoNfe;

        if ($configuracao === null || ! $configuracao->nfe_habilitada) {
            $pendencias[] = new PendenciaCadastro(
                'configuracao',
                $cedente->id,
                'A emissão de notas de venda ainda não foi ativada para esta empresa.',
                'Abrir configurações da nota de venda',
                $nome,
            );
        }

        if ($configuracao !== null && $configuracao->regimeTributario() === null) {
            $pendencias[] = new PendenciaCadastro(
                'configuracao',
                $cedente->id,
                'Falta informar o regime tributário da empresa (Simples Nacional, MEI ou Lucro Presumido/Real). É ele que define o imposto da nota.',
                'Abrir configurações da nota de venda',
                $nome,
            );
        }

        if (blank($cedente->cnpj)) {
            $pendencias[] = new PendenciaCadastro('cedente', $cedente->id, 'Falta o CNPJ da empresa.', 'Completar cadastro da empresa', $nome);
        }

        /**
         * Ao contrário do cliente, o EMITENTE de nota de venda não pode ser isento de inscrição
         * estadual: quem não tem inscrição não vende mercadoria com NF-e. A Receita recusa a nota
         * (rejeição 209), e é muito melhor o usuário descobrir isso aqui do que depois de montar
         * a venda inteira.
         */
        $inscricaoEstadual = preg_replace('/\D/', '', (string) $cedente->ie) ?? '';

        if ($inscricaoEstadual === '') {
            $pendencias[] = new PendenciaCadastro(
                'cedente',
                $cedente->id,
                'Falta a inscrição estadual da empresa. Diferente da nota de serviço, a nota de venda '
                .'exige inscrição estadual de verdade — "isento" não é aceito para quem emite.',
                'Completar cadastro da empresa',
                $nome,
            );
        }

        foreach ($this->pendenciasDeEndereco($cedente) as $pendencia) {
            $pendencias[] = $pendencia;
        }

        $codigoMunicipio = (string) ($cedente->fiscal?->codigo_municipio_ibge ?? '');

        if (! $this->municipios->pareceValido($codigoMunicipio)) {
            $pendencias[] = new PendenciaCadastro(
                'cedente',
                $cedente->id,
                'Falta o código do município da empresa. Confira se a cidade e o estado estão preenchidos corretamente.',
                'Completar cadastro da empresa',
                $nome,
            );
        }

        if ($cedente->fiscal === null || ! $cedente->fiscal->possuiCertificadoValido()) {
            $pendencias[] = new PendenciaCadastro(
                'cedente',
                $cedente->id,
                'O certificado digital da empresa está ausente ou vencido. Sem ele nenhuma nota pode ser emitida.',
                'Enviar certificado digital',
                $nome,
            );
        }

        return $pendencias;
    }

    /**
     * @return array<int, PendenciaCadastro>
     */
    public function doCliente(Cliente $cliente): array
    {
        $pendencias = [];
        $nome = $cliente->razao_social;

        $documento = $cliente->documentoNumerico();

        if (! in_array(strlen($documento), [11, 14], true)) {
            $pendencias[] = new PendenciaCadastro(
                'cliente',
                $cliente->id,
                'Falta o CPF ou o CNPJ do cliente.',
                'Completar cadastro do cliente',
                $nome,
            );
        }

        if (blank($cliente->razao_social)) {
            $pendencias[] = new PendenciaCadastro('cliente', $cliente->id, 'Falta o nome do cliente.', 'Completar cadastro do cliente', $nome);
        }

        $camposEndereco = [
            'logradouro' => 'Falta o endereço (rua) do cliente.',
            'numero' => 'Falta o número do endereço do cliente.',
            'bairro' => 'Falta o bairro do cliente.',
            'cidade' => 'Falta a cidade do cliente.',
            'uf' => 'Falta o estado do cliente.',
            'cep' => 'Falta o CEP do cliente.',
        ];

        foreach ($camposEndereco as $campo => $mensagem) {
            if (blank($cliente->{$campo})) {
                $pendencias[] = new PendenciaCadastro('cliente', $cliente->id, $mensagem, 'Completar cadastro do cliente', $nome);
            }
        }

        if (! $this->municipios->pareceValido((string) $cliente->codigo_municipio)) {
            $pendencias[] = new PendenciaCadastro(
                'cliente',
                $cliente->id,
                'Não foi possível identificar o município do cliente. Confira se a cidade está escrita corretamente e combina com o estado.',
                'Completar cadastro do cliente',
                $nome,
            );
        }

        return $pendencias;
    }

    /**
     * @return array<int, PendenciaCadastro>
     */
    public function doProduto(Produto $produto): array
    {
        $pendencias = [];
        $nome = $produto->nome;

        $ncm = preg_replace('/\D/', '', (string) $produto->ncm) ?? '';

        if (strlen($ncm) !== 8) {
            $pendencias[] = new PendenciaCadastro(
                'produto',
                $produto->id,
                'O código de classificação do produto (NCM) está incompleto — ele precisa ter 8 dígitos.',
                'Completar cadastro do produto',
                $nome,
            );
        }

        if ($produto->origem === null) {
            $pendencias[] = new PendenciaCadastro(
                'produto',
                $produto->id,
                'Falta dizer se o produto é nacional ou importado.',
                'Completar cadastro do produto',
                $nome,
            );
        }

        if ($produto->unidade === null) {
            $pendencias[] = new PendenciaCadastro(
                'produto',
                $produto->id,
                'Falta a unidade de medida do produto (peça, quilo, caixa...).',
                'Completar cadastro do produto',
                $nome,
            );
        }

        return $pendencias;
    }

    /**
     * Cenarios que a primeira versao do módulo nao sabe calcular. Bloquear e a atitude correta:
     * emitir com imposto errado sai muito mais caro do que nao emitir.
     *
     * @param  array<int, Produto>  $produtos
     * @return array<int, PendenciaCadastro>
     */
    public function bloqueiosDaOperacao(
        NfeConfiguracao $configuracao,
        Cliente $cliente,
        NfeNaturezaOperacao $natureza,
        string $ufEmitente,
        array $produtos = [],
    ): array {
        $bloqueios = [];

        $ufDestino = strtoupper(trim((string) $cliente->uf));
        $interestadual = $ufDestino !== '' && $ufDestino !== strtoupper(trim($ufEmitente));
        $regime = $configuracao->regimeTributario();

        foreach ($produtos as $produto) {
            $codigo = CodigoTributarioIcms::doProduto($produto, $natureza, $regime?->destacaIcms() ?? false);
            if ($erro = CodigoTributarioIcms::erro($codigo, $regime?->destacaIcms() ?? false)) {
                $bloqueios[] = new PendenciaCadastro(
                    'produto', $produto->id, 'Produto "'.$produto->nome.'": '.$erro,
                    'Conferir classificação fiscal do produto', $produto->nome,
                );
            }
        }

        if ($natureza->foraDoEscopoAtual()) {
            $bloqueios[] = new PendenciaCadastro(
                'configuracao',
                $configuracao->cedente_id,
                'Este tipo de venda depende de impostos que o sistema ainda não calcula (substituição tributária ou IPI). Emita esta nota pelo seu contador.',
                'Escolher outro tipo de venda',
            );
        }

        if ($regime?->destacaIcms() && $interestadual && $cliente->indicadorInscricaoEstadual() === 9) {
            $bloqueios[] = new PendenciaCadastro(
                'configuracao',
                $configuracao->cedente_id,
                'Venda para consumidor final de outro estado exige a partilha do ICMS entre os dois estados (DIFAL), cálculo que o sistema ainda não faz. Emita esta nota pelo seu contador.',
                'Escolher outro cliente ou tipo de venda',
                $cliente->razao_social,
            );
        }

        return $bloqueios;
    }

    /**
     * @return array<int, PendenciaCadastro>
     */
    private function pendenciasDeEndereco(Cedente $cedente): array
    {
        $campos = [
            'endereco' => 'Falta o endereço (rua) da empresa.',
            'endereco_numero' => 'Falta o número do endereço da empresa.',
            'bairro' => 'Falta o bairro da empresa.',
            'cidade' => 'Falta a cidade da empresa.',
            'uf' => 'Falta o estado da empresa.',
            'cep' => 'Falta o CEP da empresa.',
        ];

        $pendencias = [];

        foreach ($campos as $campo => $mensagem) {
            if (blank($cedente->{$campo})) {
                $pendencias[] = new PendenciaCadastro('cedente', $cedente->id, $mensagem, 'Completar cadastro da empresa', $cedente->razao_social);
            }
        }

        return $pendencias;
    }
}
