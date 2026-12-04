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
];
