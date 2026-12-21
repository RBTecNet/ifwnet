<?php

return [
    'debito_encargos_producao' => (bool) env('FISCAL_DEBITO_ENCARGOS_PRODUCAO', false),
    'nsu_schedule' => (bool) env('FISCAL_NSU_SCHEDULE', false),
    'token_minutes' => max(1, (int) env('FISCAL_TOKEN_MINUTES', 60)),
    'requests_per_minute' => (int) env('FISCAL_REQUESTS_PER_MINUTE', 120),
    'lock_seconds' => max(600, (int) env('FISCAL_LOCK_SECONDS', 600)),
];
