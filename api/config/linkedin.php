<?php

return [
    'client' => env('LINKEDIN_CLIENT_ID'),
    'secret' => env('LINKEDIN_CLIENT_SECRET'),
    'organization' => (string) env('LINKEDIN_ORGANIZATION_ID'),
    'name' => env('LINKEDIN_ORGANIZATION_NAME', 'Frugal Domain'),
    'version' => env('LINKEDIN_VERSION'),
    'approved' => env('LINKEDIN_APPROVED_SCOPES', ''),
    'device_hash' => env('LINKEDIN_DEVICE_SHA256', ''),
    'abilities' => env('LINKEDIN_DEVICE_ABILITIES', 'read'),
];
