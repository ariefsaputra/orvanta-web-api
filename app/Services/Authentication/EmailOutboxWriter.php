<?php

namespace App\Services\Authentication;

use App\Models\EmailOutbox;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;
use RuntimeException;

class EmailOutboxWriter
{
    private const PAYLOAD = ['schema_version' => 1];

    /**
     * Record the one logical verification event created with a new account.
     */
    public function createInitialVerificationEvent(User $user): EmailOutbox
    {
        $logicalKey = $this->encodeKey([
            'kind' => 'registration',
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
            'user_id' => (string) $user->getKey(),
        ]);

        return $this->createOrReuse($user, $logicalKey);
    }

    /**
     * Record a resend intent; a missing client key is unique to this request.
     */
    public function createResendVerificationEvent(User $user, ?string $idempotencyKey): EmailOutbox
    {
        $logicalKey = $this->encodeKey([
            'kind' => 'resend',
            'route' => EmailOutbox::VERIFICATION_NOTIFICATION_ROUTE,
            'user_id' => (string) $user->getKey(),
            'client_key' => $idempotencyKey ?? bin2hex(random_bytes(32)),
        ]);

        return $this->createOrReuse($user, $logicalKey);
    }

    /**
     * @param  array<string, string>  $parts
     *
     * @throws JsonException
     */
    private function encodeKey(array $parts): string
    {
        return json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function createOrReuse(User $user, string $logicalKey): EmailOutbox
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Email outbox events must be written inside the caller transaction.');
        }

        $keys = $this->keysByVersion();
        $hashes = [];

        foreach ($keys as $version => $secret) {
            $hashes[$version] = hash_hmac('sha256', $logicalKey, $secret);
        }

        $existing = $this->findByHashes($user, $hashes, true);

        if ($existing !== null) {
            return $existing;
        }

        $activeVersion = (int) config('email_outbox.active_key_version');

        try {
            return EmailOutbox::query()->create([
                'user_id' => $user->getKey(),
                'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
                'payload' => self::PAYLOAD,
                'status' => EmailOutbox::STATUS_PENDING,
                'attempts' => 0,
                'dispatch_attempts' => 0,
                'available_at' => now(),
                'idempotency_key_hash' => $hashes[$activeVersion],
                'idempotency_key_version' => $activeVersion,
            ]);
        } catch (QueryException $exception) {
            if (! $this->isIdempotencyUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = $this->findByHashes($user, $hashes);

            if ($existing === null) {
                throw $exception;
            }

            return $existing;
        }
    }

    /**
     * @param  array<int, string>  $hashes
     */
    private function findByHashes(User $user, array $hashes, bool $forUpdate = false): ?EmailOutbox
    {
        $query = EmailOutbox::query()
            ->where('user_id', $user->getKey())
            ->where('event_type', EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED)
            ->where(function (Builder $query) use ($hashes): void {
                foreach ($hashes as $version => $hash) {
                    $query->orWhere(function (Builder $query) use ($version, $hash): void {
                        $query->where('idempotency_key_version', $version)
                            ->where('idempotency_key_hash', $hash);
                    });
                }
            });

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @return array<int, string>
     */
    private function keysByVersion(): array
    {
        $configuredKeys = config('email_outbox.keys', []);
        $keys = [];

        if (! is_array($configuredKeys)) {
            throw new RuntimeException('Email outbox idempotency keys must be configured as a version map.');
        }

        foreach ($configuredKeys as $version => $secret) {
            if (! preg_match('/\A[1-9][0-9]{0,2}\z/', (string) $version)
                || (int) $version < 1
                || (int) $version > 255
                || ! is_string($secret)
                || strlen($secret) < 32) {
                throw new RuntimeException('Email outbox idempotency key configuration is invalid.');
            }

            $keys[(int) $version] = $secret;
        }

        $activeVersion = config('email_outbox.active_key_version');

        if (! is_numeric($activeVersion)
            || (int) $activeVersion < 1
            || (int) $activeVersion > 255
            || ! array_key_exists((int) $activeVersion, $keys)) {
            throw new RuntimeException('The active email outbox idempotency key is not configured.');
        }

        return $keys;
    }

    private function isIdempotencyUniqueViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'email_outbox_idem_version_hash_unique')
            || str_contains($message, 'email_outbox.idempotency_key_version')
            || str_contains($message, 'email_outbox.idempotency_key_hash');
    }
}
