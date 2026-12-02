<?php

namespace App\Services\Authentication;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class EmailVerificationService
{
    public function __construct(
        private readonly EmailOutboxWriter $outboxWriter,
    ) {}

    public function verificationUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'verification.confirmation',
            now()->addMinutes(60),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        );
    }

    public function verify(string $userId, string $hash): bool
    {
        $user = User::query()->find($userId);

        if ($user === null || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return false;
        }

        $verifiedAt = now();
        $updated = DB::table('users')
            ->where('id', $user->getKey())
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => $verifiedAt]);

        if ($updated !== 1) {
            return false;
        }

        $user->forceFill(['email_verified_at' => $verifiedAt]);
        event(new Verified($user));

        return true;
    }

    public function requestResend(string $email, ?string $idempotencyKey): void
    {
        DB::transaction(function () use ($email, $idempotencyKey): void {
            $user = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($user === null || $user->hasVerifiedEmail()) {
                return;
            }

            $this->outboxWriter->createResendVerificationEvent($user, $idempotencyKey);
        });
    }
}
