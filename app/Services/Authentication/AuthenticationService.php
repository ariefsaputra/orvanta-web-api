<?php

namespace App\Services\Authentication;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthenticationService
{
    private static ?string $dummyPasswordHash = null;

    public function __construct(
        private readonly EmailOutboxWriter $outboxWriter,
    ) {}

    /**
     * @param  array{name: string, email: string, password: string, tenant_name: string, device_name: string}  $attributes
     */
    public function register(array $attributes): void
    {
        if (User::query()->where('email', $attributes['email'])->exists()) {
            return;
        }

        try {
            DB::transaction(function () use ($attributes): void {
                $user = User::query()->create([
                    'name' => $attributes['name'],
                    'email' => $attributes['email'],
                    'password' => $attributes['password'],
                ]);

                $tenant = Tenant::query()->create([
                    'name' => $attributes['tenant_name'],
                ]);

                $tenant->companyProfile()->create([
                    'company_status' => 'active',
                    'timezone' => 'UTC',
                ]);
                $user->tenants()->attach($tenant->getKey(), ['role' => 'owner']);
                $this->outboxWriter->createInitialVerificationEvent($user);
            });
        } catch (QueryException $exception) {
            if ($this->isEmailUniquenessViolation($exception)) {
                return;
            }

            throw $exception;
        }

    }

    /**
     * @return array{user: User, token: string}
     */
    public function login(string $email, string $password, string $deviceName): array
    {
        $dummyPasswordHash = self::$dummyPasswordHash ??= Hash::make(bin2hex(random_bytes(32)));

        return DB::transaction(function () use ($email, $password, $deviceName, $dummyPasswordHash): array {
            $user = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();
            $passwordMatches = Hash::check($password, $user?->password ?? $dummyPasswordHash);

            if ($user === null || ! $passwordMatches || ! $user->hasVerifiedEmail() || ! $user->isActive()) {
                throw new AuthenticationException('Invalid credentials.');
            }

            return [
                'user' => $user,
                'token' => $user->createToken($deviceName)->plainTextToken,
            ];
        });
    }

    private function isEmailUniquenessViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
        $message = strtolower($exception->getMessage());

        return in_array((string) $sqlState, ['23000', '23505'], true)
            && (str_contains($message, 'users.email') || str_contains($message, 'users_email_unique'));
    }
}
