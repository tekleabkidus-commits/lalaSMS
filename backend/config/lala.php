<?php

return [
    // Temporary first-install inputs for hosts without an interactive terminal.
    'bootstrap_email' => env('LALA_BOOTSTRAP_EMAIL'),
    'bootstrap_password' => env('LALA_BOOTSTRAP_PASSWORD'),
    'pilot' => json_decode(env('SMS_PILOT', '{}'), true, flags: JSON_THROW_ON_ERROR),
    // Operator-approved exact HTTPS endpoints keyed by tenant ID.
    'destinations' => json_decode(env('WEBHOOK_DESTINATIONS', '{}'), true, flags: JSON_THROW_ON_ERROR),
];
