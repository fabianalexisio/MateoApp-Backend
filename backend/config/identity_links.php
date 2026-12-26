<?php

return [
    /*
    |--------------------------------------------------------------------------
    | External identity providers
    |--------------------------------------------------------------------------
    |
    | A provider must remain disabled until its production OAuth/OpenID Connect
    | configuration has been registered and reviewed. The link engine can then
    | be enabled without exposing an unconfigured sign-in option to people.
    |
    */
    'providers' => [
        'google' => [
            'enabled' => (bool) env('IDENTITY_LINK_GOOGLE_ENABLED', false),
            'driver' => 'google',
            'issuer' => 'https://accounts.google.com',
            'scopes' => ['openid', 'profile', 'email'],
        ],
        'microsoft' => [
            'enabled' => (bool) env('IDENTITY_LINK_MICROSOFT_ENABLED', false),
            'driver' => 'microsoft',
            'scopes' => ['openid', 'profile', 'email', 'User.Read'],
        ],
        'apple' => [
            'enabled' => (bool) env('IDENTITY_LINK_APPLE_ENABLED', false),
            'driver' => 'apple',
            'issuer' => 'https://appleid.apple.com',
            'scopes' => ['name', 'email'],
        ],
    ],
];
