<?php
// Copy to config.php in the same folder and fill in the values.
// This folder must be OUTSIDE public_html.
return [
    // SHA-256 of the shared token (never store the token itself here).
    // Generate on the Oracle server:  sudo sha256sum /etc/server-health/token
    'token_sha256' => 'PASTE_SHA256_HEX_HERE',

    // Where heartbeat and alert state are stored.
    'data_dir' => __DIR__ . '/data',

    // Alert if no heartbeat for this long (heartbeats are hourly).
    'stale_after_seconds' => 2 * 3600 + 15 * 60,

    // While a problem persists, repeat the alert this often.
    'repeat_alert_seconds' => 24 * 3600,

    // Weekly "still alive" summary: ISO day (1 = Monday ... 7 = Sunday)
    // and hour (UTC). If this email stops arriving, check the monitor itself.
    'weekly_summary_day'  => 1,
    'weekly_summary_hour' => 8,

    // Email addresses. alert_from should be a mailbox on a domain hosted
    // in this Hostinger account, or mail may be rejected or marked as spam.
    'alert_to'   => 'you@example.com',
    'alert_from' => 'monitor@your-hostinger-domain.com',
];
