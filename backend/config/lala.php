<?php

return [
    // Operator-approved exact HTTPS endpoints keyed by tenant ID.
    'destinations' => json_decode(env('WEBHOOK_DESTINATIONS', '{}'), true, flags: JSON_THROW_ON_ERROR),
];
