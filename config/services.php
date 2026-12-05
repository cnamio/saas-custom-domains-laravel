<?php

return [

    // Leave application_id and secret empty to run in sandbox mode (see app/Services/Cnamio.php).
    'cnamio' => [
        'application_id' => env('CNAMIO_APPLICATION_ID'),
        'secret' => env('CNAMIO_SECRET'),
        'ownership_key' => env('CNAMIO_OWNERSHIP_KEY'),
        'webhook_secret' => env('CNAMIO_WEBHOOK_SECRET'),
        'target' => env('CUSTOM_DOMAIN_TARGET', 'customers.example-saas.com'),
        'base_url' => env('CNAMIO_BASE_URL', 'https://api.cnamio.com'),
    ],

];
