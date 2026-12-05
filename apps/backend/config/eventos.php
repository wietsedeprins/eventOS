<?php

return [
    /*
     | Base URL of the Organizer Portal, used in e-mail links (invitations, password reset).
     */
    'portal_url' => env('EVENTOS_PORTAL_URL', 'http://localhost:5173'),

    /*
     | Lifetime of API tokens issued at login/registration.
     */
    'token_ttl_minutes' => (int) env('EVENTOS_TOKEN_TTL_MINUTES', 720),

    /*
     | Optional comma-separated list of IPs/CIDRs allowed to use the Platform Admin boundary.
     | Empty = no network restriction (development only; set it in production).
     */
    'admin_ip_allowlist' => env('EVENTOS_ADMIN_IP_ALLOWLIST', ''),

    /*
     | Visitor App: deep-link base for e-mail links, token lifetimes and top-up bounds.
     */
    'visitor' => [
        'app_link' => env('EVENTOS_VISITOR_APP_LINK', 'eventos://app'),
        'access_ttl_minutes' => (int) env('EVENTOS_VISITOR_ACCESS_TTL_MINUTES', 15),
        'refresh_ttl_days' => (int) env('EVENTOS_VISITOR_REFRESH_TTL_DAYS', 60),
        'topup_min' => (int) env('EVENTOS_TOPUP_MIN', 500),
        'topup_max' => (int) env('EVENTOS_TOPUP_MAX', 25000),
    ],

    /*
     | Ed25519 key that signs wallet snapshots for the Visitor App (base64 of the 64-byte
     | libsodium secret key). Generate with: php artisan eventos:signing-key
     */
    'snapshot_signing_key' => env('EVENTOS_SNAPSHOT_SIGNING_KEY'),
];
