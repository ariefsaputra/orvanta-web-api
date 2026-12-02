<?php

try {
    $decodedDigestKeys = json_decode(
        (string) env('EMPLOYEE_INVITATION_DIGEST_KEYS', '{}'),
        flags: JSON_THROW_ON_ERROR,
    );
    $decodedSigningKeys = json_decode(
        (string) env('EMPLOYEE_INVITATION_SIGNING_KEYS', '{}'),
        flags: JSON_THROW_ON_ERROR,
    );
} catch (JsonException $exception) {
    throw new InvalidArgumentException(
        'Employee invitation key rings must be valid JSON objects.',
        previous: $exception,
    );
}

if (! $decodedDigestKeys instanceof stdClass || ! $decodedSigningKeys instanceof stdClass) {
    throw new InvalidArgumentException('Employee invitation key rings must be valid JSON objects.');
}

return [
    'digest_active_key_version' => (int) env('EMPLOYEE_INVITATION_DIGEST_ACTIVE_KEY_VERSION', 1),
    'digest_keys' => (array) $decodedDigestKeys,
    'signing_active_key_version' => (int) env('EMPLOYEE_INVITATION_SIGNING_ACTIVE_KEY_VERSION', 1),
    'signing_keys' => (array) $decodedSigningKeys,
    'link_base_url' => env('EMPLOYEE_INVITATION_URL'),
    'ttl_hours' => (int) env('EMPLOYEE_INVITATION_TTL_HOURS', 72),
    'resend_cooldown_seconds' => (int) env('EMPLOYEE_INVITATION_RESEND_COOLDOWN_SECONDS', 60),
    'resend_limit' => (int) env('EMPLOYEE_INVITATION_RESEND_LIMIT', 3),
    'resend_window_hours' => (int) env('EMPLOYEE_INVITATION_RESEND_WINDOW_HOURS', 24),
    'max_batch_size' => (int) env('EMPLOYEE_INVITATION_OUTBOX_MAX_BATCH_SIZE', 1000),
    'max_attempts' => (int) env('EMPLOYEE_INVITATION_OUTBOX_MAX_ATTEMPTS', 8),
    'backoff_initial_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_BACKOFF_INITIAL_SECONDS', 30),
    'backoff_max_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_BACKOFF_MAX_SECONDS', 21600),
    'lease_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_LEASE_SECONDS', 90),
    'worker_timeout_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_WORKER_TIMEOUT', 45),
    'queued_stale_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_QUEUED_STALE_SECONDS', 300),
    'dispatch' => [
        'batch_size' => (int) env('EMPLOYEE_INVITATION_OUTBOX_DISPATCH_BATCH_SIZE', 100),
        'backoff_initial_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_DISPATCH_BACKOFF_INITIAL_SECONDS', 30),
        'backoff_max_seconds' => (int) env('EMPLOYEE_INVITATION_OUTBOX_DISPATCH_BACKOFF_MAX_SECONDS', 900),
    ],
];
