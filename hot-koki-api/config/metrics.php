<?php

return [
    // L'endpoint n'est jamais public par défaut. Prometheus doit présenter
    // ce jeton dans l'en-tête Authorization: Bearer <jeton>.
    'enabled' => (bool) env('METRICS_ENABLED', false),
    'token' => env('METRICS_TOKEN'),
];
