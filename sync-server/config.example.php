<?php
/**
 * Calyx Sync Mailbox — configuration.
 *
 * Copy this file to `config.php` and place it exactly one directory ABOVE
 * the web root (DOCUMENT_ROOT/../config.php, e.g. next to public_html);
 * index.php loads it from there and nowhere else. Point `data_dir` at a
 * writable directory that is also outside the web root.
 *
 * Generate a create-secret hash with:
 *   php -r "echo password_hash('choose-a-strong-secret', PASSWORD_ARGON2ID ?? PASSWORD_DEFAULT), PHP_EOL;"
 */
return [
    // Absolute filesystem path to the data directory. MUST be outside the
    // web root and writable by the PHP process. Created on first use if
    // missing (with restrictive permissions).
    'data_dir' => '/home/youruser/calyx-data',

    // Output of password_hash() for the secret required to create a new
    // share. Never store the plaintext secret here.
    'create_secret_hash' => '$argon2id$v=19$...',

    // Set true only for local development over http://localhost. Never
    // enable this on a public host.
    'allow_http_localhost' => false,

    // Hard size/count limits enforced before any body is fully read.
    'limits' => [
        'max_batch_bytes'    => 8 * 1024 * 1024,
        'max_snapshot_bytes' => 64 * 1024 * 1024,
        'max_manifest_bytes' => 256 * 1024,
        'max_join_bytes'     => 4 * 1024,
        'share_quota_bytes'  => 500 * 1024 * 1024,
        'max_shares'         => 500,
        'max_pending_joins'  => 20,
    ],

    // Batches older than this (days) are eligible for garbage collection
    // once every active device has acknowledged past them.
    'retention_days' => 90,

    // Fixed-window rate limits: [requests allowed, window in seconds].
    'rate_limits' => [
        'general' => [240, 60],   // all authenticated routes, per key
        'ip'      => [600, 60],   // all routes, per IP
        'create'  => [5, 3600],   // POST /shares, per IP
        'join'    => [10, 3600],  // POST /shares/{id}/joins, per IP
    ],
];
