<?php

return [
    'azdan' => [
        // Sending to the live Peppol network needs BOTH of these in .env.
        // Until then the driver is pinned to Azdan's test environment.
        'environment'      => env('AZDAN_ENVIRONMENT', 'test'),
        'allow_production' => (bool) env('AZDAN_ALLOW_PRODUCTION', false),

        'base_urls' => [
            'test'       => 'https://peppol-dev.azdanapps.com',
            'production' => 'https://peppol.azdanapps.com',
        ],
    ],

    'fynamics' => [
        // Same two-switch guard as Azdan. Until both are set, only the sandbox is used.
        'environment'      => env('FYNAMICS_ENVIRONMENT', 'sandbox'),
        'allow_production' => (bool) env('FYNAMICS_ALLOW_PRODUCTION', false),

        'base_urls' => [
            'sandbox'    => 'https://sandbox-uae.fynamicstax.com',
            'production' => 'https://uae.fynamicstax.com',
        ],
    ],
];
