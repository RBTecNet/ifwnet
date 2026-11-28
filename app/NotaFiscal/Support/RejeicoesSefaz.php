<?php

namespace App\NotaFiscal\Support;

/**
 * Traduz a resposta da SEFAZ para uma frase que o usuario entende, com o que fazer a seguir.
 *
 * A mensagem original da Receita e escrita para contador ("Rejeicao: Duplicidade de NF-e, com
 * diferenca na Chave de Acesso"). Jogada crua na tela, ela paralisa o usuario. Aqui cada codigo
 * vira "o que aconteceu" + "o que voce faz agora".
 *
 * Quando o codigo nao esta no dicionario, mostramos o texto da propria SEFAZ — nunca escondemos
 * a resposta dela — acompanhado da orientacao de procurar o suporte.
 */
class RejeicoesSefaz
{
    /**
     * A SEFAZ recebeu e autorizou.
     */
    public const AUTORIZADA = '100';

    /**
     * Lote recebido, resposta ainda vem depois (processamento assincrono).
     */
    public const LOTE_RECEBIDO = '103';

    public const LOTE_EM_PROCESSAMENTO = '105';

    public const LOTE_PROCESSADO = '104';

    /**
     * Servico da SEFAZ fora do ar ou em manutencao: nao e culpa da nota, so reagendar.
     */
    public const SERVICO_PARALISADO = '108';

    public const SERVICO_PARALISADO_SEM_PREVISAO = '109';

    /**
     * Ja existe nota com esta chave. Nao reemitir: consultar e reconciliar.
     */
    public const DUPLICIDADE = '204';

    public const NFE_DENEGADA = '110';

    public const NFE_JA_CANCELADA = '218';

    public const CANCELAMENTO_HOMOLOGADO = '135';

    public const EVENTO_REGISTRADO_VINCULADO = '136';

    public const NENHUM_DOCUMENTO_LOCALIZADO = '137';

    public const DOCUMENTO_LOCALIZADO = '138';

    public const INUTILIZACAO_HOMOLOGADA = '102';

    /**
     * @var array<string, array{mensagem: string, acao: string}>
     */
    private const DICIONARIO = [
        '108' => [
            'mensagem' => 'O sistema da Receita está fora do ar no momento.',
            'acao' => 'Não é problema da sua nota. Vamos tentar enviar de novo automaticamente.',
        ],
        '109' => [
            'mensagem' => 'O sistema da Receita está fora do ar, sem previsão de retorno.',
            'acao' => 'Não é problema da sua nota. Vamos continuar tentando automaticamente.',
        ],
        '110' => [
            'mensagem' => 'A Receita negou a nota por irregularidade no cadastro da sua empresa ou do cliente.',
            'acao' => 'Esta nota não pode ser reenviada. Procure o seu contador para regularizar o cadastro.',
        ],
        '204' => [
            'mensagem' => 'Esta nota já havia sido enviada antes.',
            'acao' => 'Nenhuma nota duplicada foi criada. Estamos buscando a nota original na Receita.',
        ],
        '205' => [
            'mensagem' => 'Esta nota foi denegada pela Receita e não pode mais ser usada.',
            'acao' => 'Emita uma nota nova. A numeração antiga não volta a valer.',
        ],
        '206' => [
            'mensagem' => 'Já existe uma nota com este número.',
            'acao' => 'Estamos conferindo a nota original na Receita. Não crie outra.',
        ],
        '209' => [
            'mensagem' => 'A inscrição estadual da sua empresa não é aceita pela Receita.',
            'acao' => 'Confira a inscrição estadual no cadastro da empresa. Para emitir nota de venda ela precisa ser uma inscrição de verdade — "isento" só vale para o cliente, nunca para quem emite.',
        ],
        '215' => [
            'mensagem' => 'A nota foi montada com um dado fora do formato que a Receita aceita.',
            'acao' => 'Confira os dados do cliente e dos produtos. Se continuar, chame o suporte.',
        ],
        '217' => [
            'mensagem' => 'A Receita não encontrou esta nota no sistema dela.',
            'acao' => 'A nota provavelmente não chegou a ser autorizada. Envie novamente.',
        ],
        '225' => [
            'mensagem' => 'A nota tem uma inconsistência que a Receita não aceita.',
            'acao' => 'Confira os produtos e os valores. Se continuar, chame o suporte.',
        ],
        '226' => [
            'mensagem' => 'O estado informado na sua empresa não bate com o estado que emite a nota.',
            'acao' => 'Confira o estado no cadastro da empresa.',
        ],
        '232' => [
            'mensagem' => 'A SEFAZ exigiu a inscrição estadual (IE) do destinatário, mas ela não foi informada na nota (rejeição 232).',
            'acao' => 'Confira a inscrição estadual e a condição de contribuinte em Cadastros → Clientes. Após conferir o cadastro, revise os dados fiscais desta mesma nota antes de reenviar.',
        ],
        '233' => [
            'mensagem' => 'A inscrição estadual da sua empresa não confere.',
            'acao' => 'Confira a inscrição estadual no cadastro da empresa.',
        ],
        '266' => [
            'mensagem' => 'Uma nota anterior desta sequência ainda não foi enviada.',
            'acao' => 'Envie as notas em ordem, ou inutilize o número que ficou para trás.',
        ],
        '301' => [
            'mensagem' => 'O cliente tem uma irregularidade fiscal e a Receita bloqueou a venda para ele.',
            'acao' => 'Procure o seu contador. Não é possível emitir para este cliente agora.',
        ],
        '302' => [
            'mensagem' => 'O cliente tem uma irregularidade fiscal e a Receita bloqueou a venda para ele.',
            'acao' => 'Procure o seu contador. Não é possível emitir para este cliente agora.',
        ],
        '303' => [
            'mensagem' => 'A Receita não aceita esta venda para um cliente de outro estado com o cadastro atual.',
            'acao' => 'Confira o estado e a inscrição estadual do cliente.',
        ],
        '401' => [
            'mensagem' => 'O CPF do cliente está inválido.',
            'acao' => 'Corrija o CPF no cadastro do cliente e envie de novo.',
        ],
        '402' => [
            'mensagem' => 'O CPF do cliente está irregular na Receita.',
            'acao' => 'Confirme o CPF com o cliente e corrija o cadastro.',
        ],
        '404' => [
            'mensagem' => 'A nota usou um dado que só vale para empresa do Simples Nacional.',
            'acao' => 'Confira o regime tributário nas configurações da nota de venda.',
        ],
        '434' => [
            'mensagem' => 'A nota não disse se a venda passou por um intermediador (site de vendas, aplicativo).',
            'acao' => 'É um problema do sistema, não do seu cadastro. Chame o suporte.',
        ],
        '460' => [
            'mensagem' => 'O arquivo da nota chegou corrompido à Receita.',
            'acao' => 'Vamos montar e enviar a nota novamente.',
        ],
        '461' => [
            'mensagem' => 'O arquivo da nota chegou incompleto à Receita.',
            'acao' => 'Vamos montar e enviar a nota novamente.',
        ],
        '465' => [
            'mensagem' => 'A Receita não aceitou o formato do arquivo enviado.',
            'acao' => 'Chame o suporte: é um problema do sistema, não do seu cadastro.',
        ],
        '478' => [
            'mensagem' => 'A nota foi enviada para o ambiente errado (testes x valendo).',
            'acao' => 'Confira o ambiente nas configurações da nota de venda.',
        ],
        '508' => [
            'mensagem' => 'O CNPJ da sua empresa na nota não bate com o do certificado digital.',
            'acao' => 'Confira o CNPJ no cadastro da empresa e o certificado enviado.',
        ],
        '509' => [
            'mensagem' => 'A cidade informada não confere com o estado.',
            'acao' => 'Confira a cidade e o estado no cadastro do cliente.',
        ],
        '527' => [
            'mensagem' => 'O tipo de venda escolhido não combina com a operação da nota.',
            'acao' => 'Escolha outro tipo de venda e envie de novo.',
        ],
        '528' => [
            'mensagem' => 'O valor do imposto calculado não bate com o esperado pela Receita.',
            'acao' => 'Confira o regime tributário e o percentual de imposto nas configurações.',
        ],
        '531' => [
            'mensagem' => 'O total da nota não bate com a soma dos produtos.',
            'acao' => 'Chame o suporte: é um problema de cálculo do sistema.',
        ],
        '539' => [
            'mensagem' => 'Já existe uma nota autorizada com este número, mas com conteúdo diferente.',
            'acao' => 'Não reenvie. Chame o suporte para conferir a nota original na Receita.',
        ],
        '561' => [
            'mensagem' => 'A descrição de um produto passou do tamanho que a Receita aceita.',
            'acao' => 'Encurte a descrição do produto no cadastro.',
        ],
        '562' => [
            'mensagem' => 'O código de classificação (NCM) de um produto é inválido.',
            'acao' => 'Corrija o NCM no cadastro do produto. Ele tem 8 dígitos.',
        ],
        '613' => [
            'mensagem' => 'O código de barras de um produto é inválido.',
            'acao' => 'Corrija o código de barras no cadastro do produto, ou deixe em branco.',
        ],
        '690' => [
            'mensagem' => 'A nota informa desconto maior do que o valor dos produtos.',
            'acao' => 'Revise os descontos dos itens.',
        ],
        '778' => [
            'mensagem' => 'O código de classificação (NCM) informado não existe na tabela oficial.',
            'acao' => 'Corrija o NCM no cadastro do produto.',
        ],
    ];

    /**
     * Frase para o usuario: o que aconteceu e o que fazer agora.
     */
    public static function traduzir(?string $codigo, ?string $motivoOriginal = null): string
    {
        $codigo = trim((string) $codigo);

        if (isset(self::DICIONARIO[$codigo])) {
            $entrada = self::DICIONARIO[$codigo];

            return $entrada['mensagem'].' '.$entrada['acao'];
        }

        $motivo = trim((string) $motivoOriginal);

        if ($motivo !== '') {
            return "A Receita recusou a nota com esta resposta: \"{$motivo}\". Se não souber o que corrigir, chame o suporte.";
        }

        return 'A Receita recusou a nota e não explicou o motivo. Chame o suporte.';
    }

    /**
     * Problema temporario da SEFAZ: a nota esta correta, so o servico esta fora do ar.
     * Nao marca falha nem queima numero — apenas tenta de novo mais tarde.
     */
    public static function isServicoIndisponivel(?string $codigo): bool
    {
        return in_array(trim((string) $codigo), [
            self::SERVICO_PARALISADO,
            self::SERVICO_PARALISADO_SEM_PREVISAO,
        ], true);
    }

    /**
     * A SEFAZ recebeu, mas responde depois. Precisa consultar o recibo.
     */
    public static function isProcessamentoAssincrono(?string $codigo): bool
    {
        return in_array(trim((string) $codigo), [
            self::LOTE_RECEBIDO,
            self::LOTE_EM_PROCESSAMENTO,
        ], true);
    }

    /**
     * A nota ja existe na SEFAZ. Reemitir criaria duplicidade: o certo e ir buscar a original.
     */
    public static function isDuplicidade(?string $codigo): bool
    {
        return in_array(trim((string) $codigo), [self::DUPLICIDADE, '206'], true);
    }

    /**
     * Denegada e um beco sem saida: a nota nao volta, o numero nao volta.
     */
    public static function isDenegada(?string $codigo): bool
    {
        return in_array(trim((string) $codigo), [self::NFE_DENEGADA, '205', '301', '302'], true);
    }

    public static function isAutorizada(?string $codigo): bool
    {
        return trim((string) $codigo) === self::AUTORIZADA;
    }
}
