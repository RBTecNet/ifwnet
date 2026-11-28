<?php

namespace App\NotaFiscal\Exceptions;

use RuntimeException;

/**
 * Alguem tentou fazer a numeracao voltar para tras, sobre numeros que o sistema ja usou.
 *
 * Reemitir um numero ja usado gera nota duplicada perante a Receita — e nota duplicada e
 * problema fiscal de verdade, nao um errinho de tela.
 */
class NumeracaoNaoPodeRetrocederException extends RuntimeException {}
