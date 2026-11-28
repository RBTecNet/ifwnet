<?php

return [
    'ambiente' => env('NFSE_NACIONAL_AMBIENTE', 'homologacao'),
    'versao_schema' => '1.01',
    'leiautes' => ['homologacao' => 'nt009_20261124', 'producao' => 'v1.01'],
    'timeout' => max(1, min(60, (int) env('NFSE_NACIONAL_TIMEOUT', 30))),
    'connect_timeout' => max(1, min(30, (int) env('NFSE_NACIONAL_CONNECT_TIMEOUT', 10))),
    'tentativas_retry' => max(0, min(2, (int) env('NFSE_NACIONAL_RETRY', 2))),
    'nsu_intervalo_ms' => max(1000, (int) env('NFSE_NACIONAL_NSU_INTERVALO_MS', 1000)),
    'nsu_max_paginas' => max(1, min(10, (int) env('NFSE_NACIONAL_NSU_MAX_PAGINAS', 10))),
    'dominios_permitidos' => ['nfse.gov.br'],
    'enforcar_dominio' => true,
];
