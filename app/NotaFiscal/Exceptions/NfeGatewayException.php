<?php

namespace App\NotaFiscal\Exceptions;

use RuntimeException;

/**
 * Falha ao falar com a SEFAZ ou ao preparar o que ela exige (certificado, configuracao).
 * A mensagem sempre e escrita para o usuario final ler.
 */
class NfeGatewayException extends RuntimeException {}
