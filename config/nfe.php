<?php

return ['nsu' => [
    'intervalo_minimo_minutos' => max(60, (int) env('NFE_NSU_INTERVALO_MINUTOS', 60)),
    'max_paginas_por_ciclo' => max(1, min(10, (int) env('NFE_NSU_MAX_PAGINAS', 10))),
    'pausa_entre_paginas_ms' => max(1000, (int) env('NFE_NSU_PAUSA_MS', 1000)),
]];
