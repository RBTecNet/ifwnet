<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * Carta de correcao: conserta um erro de digitacao numa nota ja autorizada.
 *
 * A carta tem limites duros, definidos em lei. Ela NAO pode mudar valores, impostos, quem vendeu,
 * quem comprou nem a data. Se o erro for um desses, o unico caminho e cancelar a nota e emitir
 * outra — e e melhor o sistema dizer isso agora do que o usuario descobrir na fiscalizacao.
 */
class CartaCorrecaoNfeAction
{
    public const MINIMO_CORRECAO = 15;

    public const MAXIMO_CORRECAO = 1000;

    /**
     * O que uma carta de correcao nao resolve. Vai para a tela, antes de o usuario escrever.
     *
     * @return array<int, string>
     */
    public static function limitesDaCarta(): array
    {
        return [
            'Valores da nota (preço, desconto, total) ou impostos',
            'Quem vendeu ou quem comprou (troca de cliente)',
            'A data em que a nota foi emitida',
            'Os produtos vendidos, quando muda a quantidade ou o item',
        ];
    }

    public function __construct(
        private readonly NfeGatewayContract $gateway,
        private readonly NfeXmlStorage $armazenamento,
    ) {}

    public function execute(Nfe $nfe, string $correcao, ?int $userId = null): NfeEvento
    {
        if ($nfe->modelo === 65) {
            throw new NfeGatewayException('NFC-e não admite carta de correção.');
        }
        if ($nfe->status !== NfeStatus::Autorizada) {
            throw new NfeGatewayException('Só é possível corrigir uma nota que foi autorizada.');
        }

        $correcao = trim($correcao);

        if (mb_strlen($correcao) < self::MINIMO_CORRECAO) {
            throw new NfeGatewayException(
                sprintf('Escreva a correção com pelo menos %d letras.', self::MINIMO_CORRECAO),
            );
        }

        if (mb_strlen($correcao) > self::MAXIMO_CORRECAO) {
            throw new NfeGatewayException(
                sprintf('A correção não pode passar de %d letras.', self::MAXIMO_CORRECAO),
            );
        }

        if (blank($nfe->chave_acesso)) {
            throw new NfeGatewayException('Esta nota não tem chave de acesso e não pode ser corrigida.');
        }

        /** Cada carta nova substitui a anterior, e a Receita numera as cartas em sequencia. */
        $sequencia = ((int) $nfe->eventos()
            ->where('tipo', NfeEvento::TIPO_CARTA_CORRECAO)
            ->where('status', NfeEvento::STATUS_REGISTRADO)
            ->max('sequencia')) + 1;

        $evento = $nfe->eventos()->create([
            'tipo' => NfeEvento::TIPO_CARTA_CORRECAO,
            'sequencia' => $sequencia,
            'texto' => $correcao,
            'status' => NfeEvento::STATUS_PENDENTE,
            'user_id' => $userId,
        ]);

        $resposta = $this->gateway->cartaCorrecao(
            $nfe->emitenteFiscal(),
            (string) $nfe->chave_acesso,
            $correcao,
            $sequencia,
        );

        $registrado = in_array($resposta->codigo, [
            RejeicoesSefaz::CANCELAMENTO_HOMOLOGADO,
            RejeicoesSefaz::EVENTO_REGISTRADO_VINCULADO,
        ], true);

        $evento->update([
            'status' => $registrado ? NfeEvento::STATUS_REGISTRADO : NfeEvento::STATUS_RECUSADO,
            'protocolo' => $resposta->protocolo,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'motivo_amigavel' => $registrado ? null : $resposta->motivoAmigavel(),
            'xml_path' => $resposta->xmlBruto !== null
                ? $this->armazenamento->guardarEvento($nfe, 'carta-correcao', $sequencia, $resposta->xmlBruto)
                : null,
        ]);

        return $evento->fresh();
    }
}
