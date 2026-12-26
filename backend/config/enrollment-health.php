<?php

// School identifiers and keys must be configured outside source control.
return [
    'enabled_schools' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENROLLMENT_HEALTH_ENABLED_SCHOOLS', ''))))),
    'declarations_enabled_schools' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENROLLMENT_DECLARATIONS_ENABLED_SCHOOLS', ''))))),
    'key_version' => env('ENROLLMENT_HEALTH_KEY_VERSION', ''),
    'keys' => json_decode((string) env('ENROLLMENT_HEALTH_KEYS', '{}'), true) ?: [],
];
