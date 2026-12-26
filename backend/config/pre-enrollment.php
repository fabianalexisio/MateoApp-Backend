<?php

// Keys and enabled schools are configured on the server, outside the repository.
return [
    'enabled_schools' => array_values(array_filter(array_map('trim', explode(',', (string) env('PRE_ENROLLMENT_ENABLED_SCHOOLS', ''))))),
    'key_version' => env('PRE_ENROLLMENT_KEY_VERSION', ''),
    'keys' => json_decode((string) env('PRE_ENROLLMENT_KEYS', '{}'), true) ?: [],
];
