<?php

return [
    'pilot' => json_decode(env('SMS_PILOT', '{}'), true, flags: JSON_THROW_ON_ERROR),
    // Operator-approved exact HTTPS endpoints keyed by tenant ID.
    'destinations' => json_decode(env('WEBHOOK_DESTINATIONS', '{}'), true, flags: JSON_THROW_ON_ERROR),
];
