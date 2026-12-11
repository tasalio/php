<?php

return [
    // The secret key (tsl_sk_…) sends everything. A public key (tsl_pk_…) sends errors and events only.
    'key' => env('TASALIO_KEY'),

    'host' => env('TASALIO_HOST'),

    // Off in the testing environment unless set.
    'enabled' => env('TASALIO_ENABLED'),

    // Scheduled tasks with ->tasalioMonitor() check in; 'all' checks in every scheduled task. Off in the
    // local and testing environments unless set to true.
    'heartbeats' => env('TASALIO_HEARTBEATS'),

    'environment' => env('TASALIO_ENVIRONMENT'),
    'release' => env('TASALIO_RELEASE'),
    'service' => env('TASALIO_SERVICE'),

    // An HTTP proxy for sending, such as http://user:pass@proxy:3128. PHP-FPM clears the process
    // environment by default (clear_env), so HTTPS_PROXY is read here rather than by cURL.
    'proxy' => env('TASALIO_PROXY', env('HTTPS_PROXY')),

    // A PEM file of extra CAs to trust, for a corporate proxy that re-signs TLS.
    'ca_bundle' => env('TASALIO_CA_BUNDLE'),

    'traces_sample_rate' => env('TASALIO_TRACES_SAMPLE_RATE', 1.0),

    // Hosts your outgoing HTTP calls send the trace and the visitor's identity to.
    'trace_propagation_targets' => array_filter(explode(',', (string) env('TASALIO_TRACE_PROPAGATION_TARGETS', ''))),

    // Requests to these paths are not traced. `*` matches anything.
    'ignore_paths' => ['up', 'horizon', 'horizon/*', 'telescope', 'telescope/*', '_debugbar/*', 'pulse', 'pulse/*', 'livewire*/livewire*.js'],

    'integrations' => [
        'requests' => true,
        'queue' => true,
        'database' => true,
        'http_client' => true,
        'commands' => true,
        'scheduler' => true,
        'mail' => true,
        'notifications' => true,
    ],

    // Any other option of Tasalio\Client, such as 'sendDefaultPii', 'redactedKeys' or 'beforeSend'.
    'options' => [],
];
