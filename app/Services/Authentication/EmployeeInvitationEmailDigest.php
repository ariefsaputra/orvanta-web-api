<?php

namespace App\Services\Authentication;

use RuntimeException;

class EmployeeInvitationEmailDigest
{
    public function activeKeyVersion(): int
    {
        $version = $this->configuredVersion(config('employee_invitations.digest_active_key_version'));
        $this->key($version);

        return $version;
    }

    public function digest(string $email, ?int $version = null): string
    {
        $version ??= $this->activeKeyVersion();

        return hash_hmac('sha256', $this->normalizeEmail($email), $this->key($version));
    }

    public function matches(string $email, string $expectedDigest, int $version): bool
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $expectedDigest)) {
            return false;
        }

        return hash_equals($expectedDigest, $this->digest($email, $version));
    }

    public function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    private function key(int $version): string
    {
        $keys = config('employee_invitations.digest_keys', []);
        $key = is_array($keys) ? ($keys[$version] ?? null) : null;

        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Employee invitation email digest key is not configured.');
        }

        return $key;
    }

    private function configuredVersion(mixed $value): int
    {
        if (! is_numeric($value) || (int) $value < 1 || (int) $value > 255) {
            throw new RuntimeException('Employee invitation digest key version is invalid.');
        }

        return (int) $value;
    }
}
