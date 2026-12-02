<?php

try {
    $decodedKeys = json_decode(
        (string) env('EMAIL_OUTBOX_IDEMPOTENCY_KEYS', '{}'),
        flags: JSON_THROW_ON_ERROR,
    );
} catch (JsonException $exception) {
    throw new InvalidArgumentException(
        'Email outbox idempotency keys must be a valid JSON object.',
        previous: $exception,
    );
}

if (! $decodedKeys instanceof stdClass) {
    throw new InvalidArgumentException('Email outbox idempotency keys must be a valid JSON object.');
}

return [
    'active_key_version' => (int) env('EMAIL_OUTBOX_IDEMPOTENCY_ACTIVE_KEY_VERSION', 1),
    'keys' => (array) $decodedKeys,
    'queue_connection' => env('EMAIL_OUTBOX_QUEUE_CONNECTION', 'email-outbox'),
    'queue' => env('EMAIL_OUTBOX_QUEUE', 'email-outbox'),
    'max_batch_size' => (int) env('EMAIL_OUTBOX_MAX_BATCH_SIZE', 1000),
    'max_attempts' => (int) env('EMAIL_OUTBOX_MAX_ATTEMPTS', 8),
    'backoff_initial_seconds' => (int) env('EMAIL_OUTBOX_BACKOFF_INITIAL_SECONDS', 30),
    'backoff_max_seconds' => (int) env('EMAIL_OUTBOX_BACKOFF_MAX_SECONDS', 21600),
    'lease_seconds' => (int) env('EMAIL_OUTBOX_LEASE_SECONDS', 90),
    'worker_timeout_seconds' => (int) env('EMAIL_OUTBOX_WORKER_TIMEOUT', 45),
    'queued_stale_seconds' => (int) env('EMAIL_OUTBOX_QUEUED_STALE_SECONDS', 300),
    'dispatch' => [
        'batch_size' => (int) env('EMAIL_OUTBOX_DISPATCH_BATCH_SIZE', 100),
        'backoff_initial_seconds' => (int) env('EMAIL_OUTBOX_DISPATCH_BACKOFF_INITIAL_SECONDS', 30),
        'backoff_max_seconds' => (int) env('EMAIL_OUTBOX_DISPATCH_BACKOFF_MAX_SECONDS', 900),
        'alert_after' => (int) env('EMAIL_OUTBOX_DISPATCH_ALERT_AFTER', 5),
    ],
    'retention' => [
        'terminal_days' => (int) env('EMAIL_OUTBOX_RETENTION_DAYS', 90),
        'cleanup_enabled' => (bool) env('EMAIL_OUTBOX_CLEANUP_ENABLED', false),
        'batch_size' => (int) env('EMAIL_OUTBOX_CLEANUP_BATCH_SIZE', 500),
    ],
];
