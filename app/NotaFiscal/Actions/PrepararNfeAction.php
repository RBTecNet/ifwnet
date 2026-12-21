<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\AmbienteNfe;
use App\Models\Nfe;
use App\Models\NfeItem;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Support\CodigoTributarioIcms;
use App\NotaFiscal\Support\TributacaoEncargos;
use Illuminate\Support\Carbon;
use NFePHP\NFe\Make;

/**
 * Monta o XML da nota no layout 4.00.
 *
 * Traduz o que esta gravado na nota para as centenas de campos que a SEFAZ exige. Toda a
 * informacao ja foi decidida antes (pelo resolvedor tributario e pelo checklist) — aqui so se
 * escreve o documento.
 */
class PrepararNfeAction
{
    /**
     * Texto que a SEFAZ EXIGE no nome do destinatario em ambiente de teste. Sem ele, a nota de
     * homologacao e rejeitada; com ele, ninguem confunde uma nota de teste com uma de verdade.
     */
    private const NOME_DESTINATARIO_HOMOLOGACAO = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

    public function execute(Nfe $nfe): string
    {
        $nfe->loadMissing(['cedente.fiscal', 'cliente', 'naturezaOperacao', 'itens', 'pagamentos', 'parcelas']);

        $cedente = $nfe->emitenteFiscal();
        $codigoMunicipioEmitente = (string) $cedente->fiscal?->codigo_municipio_ibge;

        if (strlen($codigoMunicipioEmitente) !== 7) {
            throw new NfeGatewayException('A empresa está sem o código do município. Complete o cadastro antes de emitir.');
        }

        if ($nfe->encargo_id === null) {
            foreach ($nfe->itens as $item) {
                if ($erro = CodigoTributarioIcms::erroDoItem($item, $nfe->regimeTributario()?->destacaIcms() ?? false)) {
                    throw new NfeGatewayException($erro);
                }
            }
        }

        $make = $nfe->encargo_id !== null ? new Make('PL_010g') : new Make;

        $this->identificacao($make, $nfe, $codigoMunicipioEmitente);
        $this->emitente($make, $nfe, $codigoMunicipioEmitente);
        if ($nfe->modelo !== 65 || $nfe->cliente_id !== null) {
            $this->destinatario($make, $nfe);
        }

        foreach ($nfe->itens as $item) {
            $this->item($make, $nfe, $item);
        }

        $this->totais($make, $nfe);
        $this->transporte($make, $nfe);
        $this->pagamento($make, $nfe);
        $this->informacoesAdicionais($make, $nfe);

        $xml = $make->montaNFe();

        if ($xml === '') {
            $erros = implode(' ', $make->getErrors());

            throw new NfeGatewayException("Não foi possível montar a nota. {$erros}");
        }

        return $xml;
    }

    private function identificacao(Make $make, Nfe $nfe, string $codigoMunicipioEmitente): void
    {
        $debito = $nfe->encargo_id !== null;
        $emissao = $nfe->transmitida_em ?? now();
        if ($debito) {
            $emissao = $emissao->copy()->setTimezone('America/Sao_Paulo')->setDateFrom(
                Carbon::parse($nfe->dados_debito['data'], 'America/Sao_Paulo')
            );
        }
        $presencial = $nfe->modelo === 65 || $nfe->nfce_origem_id !== null;
        $make->taginfNFe((object) ['versao' => '4.00']);

        $make->tagide((object) [
            /** Os dois primeiros digitos do codigo do municipio sao o codigo do estado. */
            'cUF' => substr($codigoMunicipioEmitente, 0, 2),
            /** Codigo da nota, gravado na criacao e SEMPRE o mesmo em todo reenvio. */
            'cNF' => $nfe->codigo_numerico,
            'natOp' => $debito ? 'Multa e juros' : $this->limitar($nfe->naturezaOperacao->nome, 60),
            'mod' => $nfe->modelo ?? 55,
            'serie' => (int) $nfe->serie,
            'nNF' => (int) $nfe->numero,
            'dhEmi' => $emissao->format('Y-m-d\TH:i:sP'),
            /** 1 = saida (venda). */
            'tpNF' => 1,
            'idDest' => $nfe->destino_operacao,
            'cMunFG' => $codigoMunicipioEmitente,
            /** Retrato, emissao normal, sem contingencia. */
            'tpImp' => $nfe->modelo === 65 ? 4 : 1,
            'tpEmis' => 1,
            'tpAmb' => $nfe->ambiente->codigoSefaz(),
            'finNFe' => $debito ? 6 : ($nfe->chave_referenciada !== null ? 4 : 1),
            'tpNFDebito' => $debito ? '04' : null,
            'indFinal' => $nfe->consumidor_final ? 1 : 0,
            /** 9 = operacao nao presencial (o padrao de quem vende e entrega). */
            'indPres' => $debito ? 0 : ($presencial ? 1 : 9),
            /**
             * Venda nao presencial obriga a dizer se houve intermediador (marketplace, aplicativo).
             * 0 = venda direta, sem intermediador — que e o caso de quem vende pelo proprio sistema.
             * Sem este campo a SEFAZ recusa a nota (rejeicao 434).
             */
            'indIntermed' => ($presencial || $debito) ? null : 0,
            'procEmi' => 0,
            'verProc' => 'Cronus',
        ]);

        /** Devolucao precisa apontar a nota original. */
        if ($nfe->chave_referenciada !== null) {
            $make->tagrefNFe((object) ['refNFe' => $nfe->chave_referenciada]);
        }
    }

    private function emitente(Make $make, Nfe $nfe, string $codigoMunicipioEmitente): void
    {
        $cedente = $nfe->emitenteFiscal();

        $make->tagEmit((object) [
            'CNPJ' => $this->digitos($cedente->cnpj),
            'xNome' => $this->limitar($cedente->razao_social, 60),
            'IE' => $this->inscricaoEstadual($cedente->ie),
            'CRT' => $nfe->crt,
        ]);

        $make->tagenderEmit((object) [
            'xLgr' => $this->limitar($cedente->endereco, 60),
            'nro' => $this->limitar($cedente->endereco_numero ?? 'S/N', 60),
            'xCpl' => $cedente->endereco_complemento !== null ? $this->limitar($cedente->endereco_complemento, 60) : null,
            'xBairro' => $this->limitar($cedente->bairro, 60),
            'cMun' => $codigoMunicipioEmitente,
            'xMun' => $this->limitar($cedente->cidade, 60),
            'UF' => strtoupper(trim((string) $cedente->uf)),
            'CEP' => $this->digitos($cedente->cep),
            'cPais' => '1058',
            'xPais' => 'BRASIL',
            'fone' => $this->telefoneParaNota($cedente->telefone),
        ]);
    }

    private function destinatario(Make $make, Nfe $nfe): void
    {
        $cliente = $nfe->cliente;
        $documento = $cliente->documentoNumerico();

        $dados = [
            'xNome' => $this->nomeDestinatario($nfe),
            'indIEDest' => $nfe->indicador_ie_destinatario,
            'email' => $this->primeiroEmail($cliente->email),
        ];

        if (strlen($documento) === 11) {
            $dados['CPF'] = $documento;
        } else {
            $dados['CNPJ'] = $documento;
        }

        /** Inscricao estadual so vai na nota quando o cliente e contribuinte de verdade. */
        if ($nfe->indicador_ie_destinatario === 1) {
            $dados['IE'] = $this->inscricaoEstadual($cliente->ie);
        }

        $make->tagdest((object) $dados);

        $make->tagenderDest((object) [
            'xLgr' => $this->limitar($cliente->logradouro, 60),
            'nro' => $this->limitar($cliente->numero ?? 'S/N', 60),
            'xCpl' => filled($cliente->complemento) ? $this->limitar($cliente->complemento, 60) : null,
            'xBairro' => $this->limitar($cliente->bairro, 60),
            'cMun' => (string) $cliente->codigo_municipio,
            'xMun' => $this->limitar($cliente->cidade, 60),
            'UF' => strtoupper(trim((string) $cliente->uf)),
            'CEP' => $this->digitos($cliente->cep),
            'cPais' => '1058',
            'xPais' => 'BRASIL',
            'fone' => $this->telefoneParaNota($cliente->telefone) ?? $this->telefoneParaNota($cliente->celular),
        ]);
    }

    private function item(Make $make, Nfe $nfe, NfeItem $item): void
    {
        $gtin = $item->gtinParaNota();
        $debito = $nfe->dados_debito['itens'][$item->ordem - 1] ?? null;

        $make->tagprod((object) [
            'item' => $item->ordem,
            'cProd' => $this->limitar($item->codigo, 60),
            'cEAN' => $gtin,
            'cEANTrib' => $gtin,
            'xProd' => $this->limitar($this->nomeProduto($nfe, $item), 120),
            'NCM' => $item->ncm,
            'CEST' => filled($item->cest) ? $this->digitos($item->cest) : null,
            'CFOP' => $item->cfop,
            'uCom' => $this->limitar($item->unidade, 6),
            'qCom' => $this->numero($item->quantidade, 4),
            'vUnCom' => $this->numero($item->valor_unitario, 4),
            'vProd' => $this->numero((float) $item->quantidade * (float) $item->valor_unitario, 2),
            'uTrib' => $this->limitar($item->unidade, 6),
            'qTrib' => $this->numero($item->quantidade, 4),
            'vUnTrib' => $this->numero($item->valor_unitario, 4),
            'vFrete' => (float) $item->valor_frete > 0 ? $item->valor_frete : null,
            'vSeg' => (float) $item->valor_seguro > 0 ? $item->valor_seguro : null,
            'vOutro' => (float) $item->outras_despesas > 0 ? $item->outras_despesas : null,
            'vDesc' => (float) $item->valor_desconto > 0 ? $this->numero($item->valor_desconto, 2) : null,
            /** 1 = este item entra no total da nota. */
            'indTot' => 1,
            'vItem' => $debito['total'] ?? null,
        ]);

        $make->tagimposto((object) ['item' => $item->ordem]);

        if ($nfe->encargo_id !== null) {
            if ($debito === null) {
                throw new NfeGatewayException('O item não possui o rateio de encargos.');
            }
            $grupo = ['item' => $item->ordem, 'CST' => $debito['cst'], 'cClassTrib' => $debito['c_class_trib']];
            if (isset($debito['aliquotas'])) {
                $grupo['vBC'] = $debito['base'];
                $grupo['vIBS'] = bcadd($debito['ibs_uf'], $debito['ibs_mun'], 2);
                foreach (TributacaoEncargos::COMPONENTES as $nome => $tag) {
                    $grupo["g{$tag}_p{$tag}"] = $debito['aliquotas'][$nome];
                    $grupo["g{$tag}_v{$tag}"] = $debito[$nome];
                    if (isset($debito['reducao'][$nome])) {
                        $grupo["g{$tag}_pRedAliq"] = $debito['reducao'][$nome];
                        $grupo["g{$tag}_pAliqEfet"] = $debito['efetivas'][$nome];
                    }
                    if (isset($debito['diferimento'][$nome])) {
                        $grupo["g{$tag}_pDif"] = $debito['diferimento'][$nome];
                        $grupo["g{$tag}_vDif"] = $debito['diferidos'][$nome];
                    }
                }
            }
            $make->tagIBSCBS((object) $grupo);
            $make->tagDFeReferenciado((object) [
                'item' => $item->ordem, 'chaveAcesso' => $nfe->dados_debito['chave'], 'nItem' => $debito['item'],
            ]);

            return;
        }

        $this->icms($make, $nfe, $item);
        $this->pisCofins($make, $nfe, $item);
    }

    private function icms(Make $make, Nfe $nfe, NfeItem $item): void
    {
        $origem = $item->origem?->value ?? 0;

        /**
         * O Simples Nacional nao destaca ICMS: usa os codigos CSOSN, numa tag propria.
         * O Regime Normal destaca, com base de calculo e aliquota.
         */
        if (! ($nfe->regimeTributario()?->destacaIcms() ?? false)) {
            $make->tagICMSSN((object) [
                'item' => $item->ordem,
                'orig' => $origem,
                'CSOSN' => trim((string) $item->cst_csosn),
            ]);

            return;
        }

        $make->tagICMS((object) [
            'item' => $item->ordem,
            'orig' => $origem,
            'CST' => trim((string) $item->cst_csosn),
            /** 3 = base de calculo pelo valor da operacao. */
            'modBC' => 3,
            'vBC' => $this->numero($item->icms_base, 2),
            'pICMS' => $this->numero($item->icms_aliquota, 2),
            'vICMS' => $this->numero($item->icms_valor, 2),
        ]);
    }

    /**
     * PIS e COFINS entram como informacao obrigatoria, sem calculo de credito nesta versao.
     * Simples usa o codigo 49 ("outras operacoes"); Regime Normal, o 99.
     */
    private function pisCofins(Make $make, Nfe $nfe, NfeItem $item): void
    {
        $cst = ($nfe->regimeTributario()?->destacaIcms() ?? false) ? '99' : '49';

        $make->tagPIS((object) [
            'item' => $item->ordem,
            'CST' => $cst,
            'vBC' => '0.00',
            'pPIS' => '0.00',
            'vPIS' => '0.00',
        ]);

        $make->tagCOFINS((object) [
            'item' => $item->ordem,
            'CST' => $cst,
            'vBC' => '0.00',
            'pCOFINS' => '0.00',
            'vCOFINS' => '0.00',
        ]);
    }

    private function totais(Make $make, Nfe $nfe): void
    {
        if ($nfe->encargo_id !== null) {
            $make->tagTotal((object) ['vNFTot' => $nfe->valor_total]);
        }
        $make->tagICMSTot((object) [
            'vBC' => $this->numero($nfe->valor_icms_base, 2),
            'vICMS' => $this->numero($nfe->valor_icms, 2),
            'vICMSDeson' => '0.00',
            'vFCP' => '0.00',
            'vBCST' => '0.00',
            'vST' => '0.00',
            'vFCPST' => '0.00',
            'vFCPSTRet' => '0.00',
            'vProd' => $this->numero($nfe->valor_produtos, 2),
            'vFrete' => $this->numero($nfe->valor_frete, 2),
            'vSeg' => $nfe->valor_seguro ?? '0.00',
            'vDesc' => $this->numero($nfe->valor_desconto, 2),
            'vII' => '0.00',
            'vIPI' => '0.00',
            'vIPIDevol' => '0.00',
            'vPIS' => '0.00',
            'vCOFINS' => '0.00',
            'vOutro' => $nfe->outras_despesas ?? '0.00',
            'vNF' => $this->numero($nfe->encargo_id !== null ? $nfe->valor_produtos : $nfe->valor_total, 2),
        ]);
    }

    private function transporte(Make $make, Nfe $nfe): void
    {
        $make->tagtransp((object) ['modFrete' => $nfe->modalidade_frete]);
    }

    private function pagamento(Make $make, Nfe $nfe): void
    {
        $make->tagpag((object) []);

        foreach ($nfe->pagamentos as $pagamento) {
            $make->tagdetPag((object) [
                /** 0 = a vista, 1 = a prazo. */
                'indPag' => $pagamento->a_prazo ? 1 : 0,
                'tPag' => $pagamento->forma->value,
                'vPag' => $this->numero($pagamento->valor, 2),
                ...($pagamento->integracao ?? []),
            ]);
        }

        /** Venda a prazo tambem descreve as parcelas (duplicatas) na nota. */
        if ($nfe->parcelas->isNotEmpty()) {
            $make->tagfat((object) [
                'nFat' => (string) $nfe->numero,
                'vOrig' => $this->numero($nfe->valor_total, 2),
                'vDesc' => '0.00',
                'vLiq' => $this->numero($nfe->valor_total, 2),
            ]);

            foreach ($nfe->parcelas as $parcela) {
                $make->tagdup((object) [
                    'nDup' => str_pad((string) $parcela->numero, 3, '0', STR_PAD_LEFT),
                    'dVenc' => $parcela->vencimento->format('Y-m-d'),
                    'vDup' => $this->numero($parcela->valor, 2),
                ]);
            }
        }
    }

    private function informacoesAdicionais(Make $make, Nfe $nfe): void
    {
        if (blank($nfe->informacoes_complementares)) {
            return;
        }

        $make->taginfAdic((object) [
            'infCpl' => $this->limitar($nfe->informacoes_complementares, 5000),
        ]);
    }

    /**
     * Em ambiente de teste a SEFAZ exige este nome exato no destinatario. Forcamos aqui, no
     * ultimo instante, para que nenhuma nota de teste seja confundida com uma nota real.
     */
    private function nomeDestinatario(Nfe $nfe): string
    {
        if ($nfe->ambiente === AmbienteNfe::Homologacao) {
            return self::NOME_DESTINATARIO_HOMOLOGACAO;
        }

        return $this->limitar($nfe->cliente->razao_social, 60);
    }

    /**
     * Em homologacao, ate a descricao do primeiro item precisa ser a frase padrao da SEFAZ.
     */
    private function nomeProduto(Nfe $nfe, NfeItem $item): string
    {
        if ($nfe->ambiente === AmbienteNfe::Homologacao && $item->ordem === 1) {
            return $nfe->modelo === 65 ? 'NOTA FISCAL EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL' : self::NOME_DESTINATARIO_HOMOLOGACAO;
        }

        return $item->descricao;
    }

    private function inscricaoEstadual(?string $ie): string
    {
        $texto = strtoupper(trim((string) $ie));

        if ($texto === 'ISENTO') {
            return 'ISENTO';
        }

        return $this->digitos($texto);
    }

    private function primeiroEmail(?string $emails): ?string
    {
        if (blank($emails)) {
            return null;
        }

        $lista = preg_split('/[;,]+/', (string) $emails) ?: [];
        $primeiro = trim((string) ($lista[0] ?? ''));

        return filter_var($primeiro, FILTER_VALIDATE_EMAIL) ? $primeiro : null;
    }

    /**
     * O telefone da nota aceita de 6 a 14 digitos. O cadastro, nao: ele guarda texto livre, e ja
     * apareceu campo com dois numeros grudados (17 digitos), que a SEFAZ recusa.
     *
     * Telefone e informacao OPCIONAL na NF-e. Entao, em vez de derrubar a nota inteira por causa
     * de um telefone mal digitado, simplesmente nao mandamos o telefone — a venda vale do mesmo
     * jeito, e o usuario nao fica preso a um campo que nem precisava estar la.
     */
    private function telefoneParaNota(?string $telefone): ?string
    {
        $digitos = $this->digitos($telefone);

        if (strlen($digitos) < 6 || strlen($digitos) > 14) {
            return null;
        }

        return $digitos;
    }

    private function digitos(?string $valor): string
    {
        return preg_replace('/\D/', '', (string) $valor) ?? '';
    }

    private function limitar(?string $texto, int $tamanho): string
    {
        return mb_substr(trim((string) $texto), 0, $tamanho);
    }

    private function numero(mixed $valor, int $casas): string
    {
        return number_format((float) $valor, $casas, '.', '');
    }
}
