<?php

return [
    // The secret key (tsl_sk_…) sends everything. A public key (tsl_pk_…) sends errors and events only.
    'key' => env('TASALIO_KEY'),

    'host' => env('TASALIO_HOST'),

    // Off in the testing environment unless set.
    'enabled' => env('TASALIO_ENABLED'),

    'environment' => env('TASALIO_ENVIRONMENT'),
    'release' => env('TASALIO_RELEASE'),
    'service' => env('TASALIO_SERVICE'),

    'traces_sample_rate' => env('TASALIO_TRACES_SAMPLE_RATE', 1.0),

    // Hosts your outgoing HTTP calls send the trace and the visitor's identity to.
    'trace_propagation_targets' => array_filter(explode(',', (string) env('TASALIO_TRACE_PROPAGATION_TARGETS', ''))),

    // Requests to these paths are not traced. `*` matches anything.
    'ignore_paths' => ['up', 'horizon*', 'telescope*', '_debugbar*', 'pulse*', 'livewire/livewire.js'],

    'integrations' => [
        'requests' => true,
        'queue' => true,
        'database' => true,
        'http_client' => true,
        'commands' => true,
        'scheduler' => true,
    ],

    // Any other option of Tasalio\Client, such as 'sendDefaultPii', 'redactedKeys' or 'beforeSend'.
    'options' => [],
];
