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

    /*
     | Payment providers (swappable, see EventOS\Modules\Payments\Contracts\PaymentProvider).
     | The sandbox provider moves no real money and is refused in production.
     */
    'payments' => [
        'default' => env('EVENTOS_PAYMENT_PROVIDER', 'sandbox'),
        'intent_ttl_minutes' => (int) env('EVENTOS_PAYMENT_INTENT_TTL_MINUTES', 30),
        'providers' => [
            'sandbox' => [
                'enabled' => (bool) env('EVENTOS_SANDBOX_PAYMENTS', env('APP_ENV') !== 'production'),
                'webhook_secret' => env('EVENTOS_SANDBOX_WEBHOOK_SECRET'),
                'tolerance_seconds' => 300,
            ],
        ],
    ],

    /*
     | Offline budgets (wallet reservations for offline payments; settlement in a later sprint).
     */
    'reservations' => [
        'max_amount' => (int) env('EVENTOS_RESERVATION_MAX', 5000),
        'ttl_hours' => (int) env('EVENTOS_RESERVATION_TTL_HOURS', 24),
    ],

    /*
     | EventOS Local Server and offline payments (docs/OFFLINE-PROTOCOL.md v2). The policy values
     | are the defaults of every event; organizers can tighten or loosen them per event.
     */
    /*
     | Push notifications for the visitor app (Sprint 9). Driver `log` writes the messages to the
     | log (development, tests); `fcm` sends them through Firebase Cloud Messaging HTTP v1
     | (Android and iOS) with a service account.
     */
    'push' => [
        'driver' => env('EVENTOS_PUSH_DRIVER', 'log'),
        'fcm' => [
            'project_id' => env('EVENTOS_FCM_PROJECT_ID'),
            // Path to the service account JSON (never committed).
            'credentials' => env('EVENTOS_FCM_CREDENTIALS'),
        ],
        // At most this many push notifications per event per hour (protects visitors).
        'max_per_event_per_hour' => (int) env('EVENTOS_PUSH_MAX_PER_HOUR', 10),
    ],

    'edge' => [
        'enrollment_code_minutes' => 15,
        'server_certificate_days' => 30,
        'device_certificate_days' => 30,
        // An expired allocation held by a local server is only released by maintenance after
        // this grace period, so payments authorized before the expiry can still be synced.
        'settle_grace_hours' => (int) env('EVENTOS_EDGE_SETTLE_GRACE_HOURS', 72),
        'max_allocations_per_request' => 200,
        // After a recall a wallet gets no new offline allocation for this long.
        'recall_cooldown_hours' => 24,
        'max_records_per_batch' => 500,
        'policy' => [
            'max_transaction_amount' => (int) env('EVENTOS_OFFLINE_MAX_TX', 10000),
            'wallet_allocation_amount' => (int) env('EVENTOS_OFFLINE_WALLET_ALLOCATION', 15000),
            'max_wallet_unsynced_amount' => (int) env('EVENTOS_OFFLINE_WALLET_UNSYNCED', 10000),
            'max_terminal_unsynced_amount' => (int) env('EVENTOS_OFFLINE_TERMINAL_UNSYNCED', 250000),
            'allocation_ttl_minutes' => (int) env('EVENTOS_OFFLINE_ALLOCATION_TTL', 720),
            'max_offline_minutes' => (int) env('EVENTOS_OFFLINE_MAX_MINUTES', 240),
            'clock_skew_seconds' => (int) env('EVENTOS_OFFLINE_CLOCK_SKEW', 120),
        ],
    ],

    /*
     | Point of sale: how long a cashier may void their own sale (event.sales.void).
     | After that a refund by someone with event.refunds.create is needed.
     */
    'pos' => [
        'void_window_minutes' => (int) env('EVENTOS_POS_VOID_WINDOW_MINUTES', 10),
    ],

    /*
     | White-label (docs/WHITE-LABEL.md). platform_hosts: the platform's own hostnames (comma
     | separated; the portal and app URL hosts are always included) — a customer can never claim
     | these or anything below them. cname_target: what customers point their domain to.
     | tls_ask_token: shared secret of the reverse proxy's on-demand TLS check (empty = refuse all).
     */
    'white_label' => [
        'platform_hosts' => env('EVENTOS_PLATFORM_HOSTS', 'eventos.app,localhost'),
        'cname_target' => env('EVENTOS_CUSTOM_DOMAIN_TARGET', 'custom.eventos.app'),
        'tls_ask_token' => env('EVENTOS_TLS_ASK_TOKEN', ''),
    ],

    /*
    | Operations (docs/OPERATIONS.md). health_token: needed for the detailed health report
    | (monitoring); without it only the public liveness answer is given. Heartbeats older than
    | their max age make the health report degraded (scheduler: minutes, backup: hours).
    */
    'operations' => [
        'health_token' => env('EVENTOS_HEALTH_TOKEN', ''),
        'backup_recipient' => env('EVENTOS_BACKUP_RECIPIENT', ''),
        'heartbeats' => [
            'scheduler' => (int) env('EVENTOS_HEARTBEAT_SCHEDULER_MAX_MINUTES', 5),
            'backup' => (int) env('EVENTOS_HEARTBEAT_BACKUP_MAX_MINUTES', 26 * 60),
            'reconciliation' => (int) env('EVENTOS_HEARTBEAT_RECONCILIATION_MAX_MINUTES', 26 * 60),
            'privacy_prune' => (int) env('EVENTOS_HEARTBEAT_PRIVACY_PRUNE_MAX_MINUTES', 26 * 60),
            // Monthly restore test (docs/OPERATIONS.md §4): 32 days. Set to 0 to stop monitoring it.
            'restore_test' => (int) env('EVENTOS_HEARTBEAT_RESTORE_TEST_MAX_MINUTES', 32 * 24 * 60),
        ],
        'max_failed_jobs' => (int) env('EVENTOS_HEALTH_MAX_FAILED_JOBS', 0),
        'max_queue_backlog' => (int) env('EVENTOS_HEALTH_MAX_QUEUE_BACKLOG', 1000),
    ],

    /*
    | Retention of personal data (docs/GDPR.md §3), applied daily by eventos:privacy:prune.
    | Financial records (ledger, payments, refunds, sales) are kept 7 years by law and are never
    | pruned here. visitor_inactive_months: anonymise visitor accounts without login and without
    | money owed after this many months; null = off (a decision per controller, see GDPR.md).
    */
    'privacy' => [
        'access_log_months' => (int) env('EVENTOS_RETENTION_ACCESS_LOG_MONTHS', 24),
        'audit_ip_months' => (int) env('EVENTOS_RETENTION_AUDIT_IP_MONTHS', 12),
        'push_device_inactive_months' => (int) env('EVENTOS_RETENTION_PUSH_DEVICE_MONTHS', 12),
        'token_grace_days' => (int) env('EVENTOS_RETENTION_TOKEN_GRACE_DAYS', 30),
        // Empty or unset = never. A value below 6 months is refused by the prune command.
        'visitor_inactive_months' => filled(env('EVENTOS_RETENTION_VISITOR_INACTIVE_MONTHS')) ? (int) env('EVENTOS_RETENTION_VISITOR_INACTIVE_MONTHS') : null,
    ],
];
