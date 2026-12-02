<?php

namespace App\Services\Authentication;

use App\Models\EmployeeInvitation;
use RuntimeException;

class EmployeeInvitationCapability
{
    /**
     * @return array{expires: int, token_version: int, signing_key_version: int, signature: string}
     */
    public function issue(EmployeeInvitation $invitation): array
    {
        $version = (int) $invitation->signing_key_version;
        $expires = $invitation->expires_at->getTimestamp();

        return [
            'expires' => $expires,
            'token_version' => (int) $invitation->token_version,
            'signing_key_version' => $version,
            'signature' => $this->signature($invitation, (int) $invitation->token_version, $expires, $version),
        ];
    }

    /**
     * @param  array{expires: int, token_version: int, signing_key_version: int, signature: string}  $capability
     */
    public function verify(EmployeeInvitation $invitation, array $capability): bool
    {
        if ($capability['token_version'] !== (int) $invitation->token_version
            || $capability['signing_key_version'] !== (int) $invitation->signing_key_version
            || $capability['expires'] !== $invitation->expires_at->getTimestamp()
            || $capability['expires'] <= now()->getTimestamp()
            || ! preg_match('/\A[a-f0-9]{64}\z/', $capability['signature'])) {
            return false;
        }

        return hash_equals(
            $this->signature(
                $invitation,
                $capability['token_version'],
                $capability['expires'],
                $capability['signing_key_version'],
            ),
            $capability['signature'],
        );
    }

    public function activeKeyVersion(): int
    {
        $value = config('employee_invitations.signing_active_key_version');

        if (! is_numeric($value) || (int) $value < 1 || (int) $value > 255) {
            throw new RuntimeException('Employee invitation signing key version is invalid.');
        }

        $version = (int) $value;
        $this->key($version);

        return $version;
    }

    private function signature(
        EmployeeInvitation $invitation,
        int $tokenVersion,
        int $expires,
        int $keyVersion,
    ): string {
        $payload = implode("\n", [
            'orvanta.employee-invitation.accept.v1',
            (string) $invitation->getKey(),
            (string) $invitation->tenant_id,
            (string) $tokenVersion,
            (string) $expires,
            (string) $keyVersion,
        ]);

        return hash_hmac('sha256', $payload, $this->key($keyVersion));
    }

    private function key(int $version): string
    {
        $keys = config('employee_invitations.signing_keys', []);
        $key = is_array($keys) ? ($keys[$version] ?? null) : null;

        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Employee invitation signing key is not configured.');
        }

        return $key;
    }
}
