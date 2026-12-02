<?php

namespace App\Services\Authentication;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationOutbox;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EmployeeInvitationService
{
    private const RESEND_LIMIT = 3;

    private const RESEND_WINDOW_HOURS = 24;

    private const COOLDOWN_SECONDS = 60;

    private const EXPIRY_HOURS = 72;

    public function __construct(
        private readonly EmployeeInvitationEmailDigest $emailDigest,
        private readonly EmployeeInvitationCapability $capability,
        private readonly EmployeeInvitationOutboxWriter $outboxWriter,
        private readonly EmployeeUserLinkService $links,
        private readonly EmailOutboxWriter $verificationOutboxWriter,
    ) {}

    public function create(Tenant $tenant, string $employeeId, User $actor): EmployeeInvitation
    {
        return DB::transaction(function () use ($tenant, $employeeId, $actor): EmployeeInvitation {
            $employee = $this->lockEmployee($tenant, $employeeId);
            $this->assertOwner($tenant, $actor);
            $this->assertEmployeeCanBeInvited($employee);

            $pending = EmployeeInvitation::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('employee_id', $employee->getKey())
                ->where('status', EmployeeInvitation::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if ($pending !== null && $pending->expires_at->isPast()) {
                $this->expire($tenant, $employee, $pending, $actor, 'invitation_expired');
                $pending = null;
            } elseif ($pending !== null
                && ! $this->emailDigest->matches(
                    (string) $employee->email,
                    $pending->recipient_email_hmac,
                    $pending->digest_key_version,
                )) {
                $this->cancelForEmailChange($employee, $pending, $actor);
                $pending = null;
            }

            if ($pending !== null) {
                throw new EmployeeInvitationException(
                    'CONFLICT',
                    409,
                    'A pending invitation already exists for this employee.',
                );
            }

            if ($this->links->activeForEmployee($tenant, (string) $employee->getKey(), true) !== null) {
                throw new EmployeeInvitationException(
                    'EMPLOYEE_ACCOUNT_ALREADY_LINKED',
                    409,
                    'Employee already has an active account link.',
                );
            }

            $hasPriorDelivery = $this->hasPriorDelivery($tenant, $employee);
            $deliveryKind = $hasPriorDelivery
                ? EmployeeInvitation::DELIVERY_REINVITE
                : EmployeeInvitation::DELIVERY_INITIAL;

            if ($hasPriorDelivery) {
                $this->assertDeliveryAllowance($tenant, $employee, $deliveryKind);
            }

            $digestVersion = $this->emailDigest->activeKeyVersion();
            $invitation = EmployeeInvitation::query()->create([
                'tenant_id' => $tenant->getKey(),
                'employee_id' => $employee->getKey(),
                'invited_by_user_id' => $actor->getKey(),
                'recipient_email_hmac' => $this->emailDigest->digest((string) $employee->email, $digestVersion),
                'digest_key_version' => $digestVersion,
                'signing_key_version' => $this->capability->activeKeyVersion(),
                'status' => EmployeeInvitation::STATUS_PENDING,
                'token_version' => 1,
                'expires_at' => now()->addHours(self::EXPIRY_HOURS),
            ]);

            $this->outboxWriter->createDelivery($invitation, $deliveryKind, $actor);

            return $invitation;
        });
    }

    public function resend(Tenant $tenant, string $invitationId, User $actor): EmployeeInvitation
    {
        $result = DB::transaction(function () use ($tenant, $invitationId, $actor): EmployeeInvitation|EmployeeInvitationException {
            $candidate = $this->invitationCandidate($tenant, $invitationId);
            $employee = $this->lockEmployee($tenant, (string) $candidate->employee_id);

            $invitation = EmployeeInvitation::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($invitationId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOwner($tenant, $actor);
            $this->assertPending($invitation);
            $this->assertEmployeeCanBeInvited($employee);

            if ($this->links->activeForEmployee($tenant, (string) $employee->getKey(), true) !== null) {
                throw new EmployeeInvitationException(
                    'EMPLOYEE_ACCOUNT_ALREADY_LINKED',
                    409,
                    'Employee already has an active account link.',
                );
            }

            if (! $this->emailDigest->matches(
                (string) $employee->email,
                $invitation->recipient_email_hmac,
                $invitation->digest_key_version,
            )) {
                $this->cancelForEmailChange($employee, $invitation, $actor);

                return new EmployeeInvitationException(
                    'INVITATION_INVALID',
                    422,
                    'Invitation is no longer valid.',
                );
            }

            $this->assertDeliveryAllowance($tenant, $employee, EmployeeInvitation::DELIVERY_RESEND);
            $invitation->forceFill([
                'token_version' => $invitation->token_version + 1,
                'expires_at' => now()->addHours(self::EXPIRY_HOURS),
                'signing_key_version' => $this->capability->activeKeyVersion(),
                'digest_key_version' => $this->emailDigest->activeKeyVersion(),
                'recipient_email_hmac' => $this->emailDigest->digest((string) $employee->email),
            ])->save();

            EmployeeInvitationOutbox::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('invitation_id', $invitation->getKey())
                ->whereIn('status', [
                    EmployeeInvitationOutbox::STATUS_PENDING,
                    EmployeeInvitationOutbox::STATUS_QUEUED,
                    EmployeeInvitationOutbox::STATUS_PROCESSING,
                ])
                ->update([
                    'status' => EmployeeInvitationOutbox::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancellation_reason' => 'superseded',
                    'queue_job_id' => null,
                    'processing_started_at' => null,
                    'lease_expires_at' => null,
                    'lease_token' => null,
                    'updated_at' => now(),
                ]);

            $this->outboxWriter->createDelivery(
                $invitation,
                EmployeeInvitation::DELIVERY_RESEND,
                $actor,
            );

            return $invitation;
        });

        if ($result instanceof EmployeeInvitationException) {
            throw $result;
        }

        return $result;
    }

    public function cancel(Tenant $tenant, string $invitationId, User $actor): EmployeeInvitation
    {
        return DB::transaction(function () use ($tenant, $invitationId, $actor): EmployeeInvitation {
            $candidate = $this->invitationCandidate($tenant, $invitationId);
            $employee = $this->lockEmployee($tenant, (string) $candidate->employee_id);
            $invitation = EmployeeInvitation::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($invitationId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOwner($tenant, $actor);
            $this->assertPending($invitation);
            $invitation->forceFill([
                'status' => EmployeeInvitation::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $this->cancelOutbox($tenant, $invitation, 'owner_cancelled');
            $this->outboxWriter->record($employee, $invitation, $actor, 'invitation_cancelled');

            return $invitation;
        });
    }

    /**
     * Public route: deliberately returns no state and never reveals account existence.
     *
     * @param  array{expires: int, token_version: int, signing_key_version: int, signature: string}  $token
     */
    public function registerFromInvitation(
        string $invitationId,
        array $token,
        string $name,
        string $password,
    ): void {
        try {
            DB::transaction(function () use ($invitationId, $token, $name, $password): void {
                $candidate = EmployeeInvitation::query()->whereKey($invitationId)->first();

                if ($candidate === null) {
                    return;
                }

                $tenant = Tenant::query()->whereKey($candidate->tenant_id)->first();
                if ($tenant === null) {
                    return;
                }

                $employee = Employee::withTrashed()
                    ->where('tenant_id', $tenant->getKey())
                    ->whereKey($candidate->employee_id)
                    ->lockForUpdate()
                    ->first();

                if ($employee === null) {
                    return;
                }
                $invitation = EmployeeInvitation::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->whereKey($invitationId)
                    ->lockForUpdate()
                    ->first();

                if ($invitation === null
                    || $invitation->status !== EmployeeInvitation::STATUS_PENDING
                    || ! $this->capability->verify($invitation, $token)) {
                    return;
                }

                if (! $this->employeeEmailIsCurrent($employee, $invitation)) {
                    $this->cancelForEmailChange($employee, $invitation, null);

                    return;
                }

                if (! $this->employeeCanAccept($employee)
                    || $this->links->activeForEmployee($tenant, (string) $employee->getKey(), true) !== null) {
                    return;
                }

                $email = $this->emailDigest->normalizeEmail((string) $employee->email);
                if (User::query()->where('email', $email)->lockForUpdate()->exists()) {
                    return;
                }

                $user = User::query()->create([
                    'name' => trim($name),
                    'email' => $email,
                    'password' => $password,
                ]);

                $this->verificationOutboxWriter->createInitialVerificationEvent($user);
                $this->outboxWriter->record(
                    $employee,
                    $invitation,
                    null,
                    'registration_started',
                );
            });
        } catch (QueryException $exception) {
            if (! $this->isUserEmailUniquenessViolation($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * @param  array{expires: int, token_version: int, signing_key_version: int, signature: string}  $token
     */
    public function accept(string $invitationId, array $token, User $authenticatedUser): EmployeeInvitation
    {
        $result = DB::transaction(function () use ($invitationId, $token, $authenticatedUser): EmployeeInvitation|EmployeeInvitationException {
            $candidate = EmployeeInvitation::query()->whereKey($invitationId)->first();

            if ($candidate === null) {
                return $this->invalidInvitation();
            }

            $tenant = Tenant::query()->whereKey($candidate->tenant_id)->first();
            if ($tenant === null) {
                return $this->invalidInvitation();
            }

            $employee = Employee::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($candidate->employee_id)
                ->lockForUpdate()
                ->first();

            $invitation = EmployeeInvitation::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($invitationId)
                ->lockForUpdate()
                ->first();

            if ($employee === null || $invitation === null) {
                return $this->invalidInvitation();
            }

            if ($invitation->status === EmployeeInvitation::STATUS_PENDING
                && $invitation->expires_at->isPast()) {
                $this->expire($tenant, $employee, $invitation, null, 'invitation_expired');

                return new EmployeeInvitationException(
                    'INVITATION_EXPIRED',
                    422,
                    'Invitation is no longer valid.',
                );
            }

            if (! $this->capability->verify($invitation, $token)) {
                return $this->invalidInvitation();
            }

            $user = User::query()->whereKey($authenticatedUser->getKey())->lockForUpdate()->first();

            if ($user === null || ! $user->isActive() || ! $user->hasVerifiedEmail()) {
                return new EmployeeInvitationException(
                    'INVITATION_INVALID',
                    403,
                    'Invitation cannot be accepted by this account.',
                );
            }

            if ($invitation->status === EmployeeInvitation::STATUS_ACCEPTED) {
                if ((int) $invitation->claimed_user_id === (int) $user->getKey()
                    && $this->activeAcceptanceExists($tenant, $employee, $user)) {
                    return $invitation;
                }

                return new EmployeeInvitationException(
                    'INVITATION_ALREADY_USED',
                    409,
                    'Invitation is no longer available.',
                );
            }

            if ($invitation->status === EmployeeInvitation::STATUS_CANCELLED) {
                return new EmployeeInvitationException(
                    'INVITATION_CANCELLED',
                    422,
                    'Invitation is no longer valid.',
                );
            }

            if ($invitation->status !== EmployeeInvitation::STATUS_PENDING) {
                return $this->invalidInvitation();
            }

            if (! $this->employeeCanAccept($employee)) {
                return new EmployeeInvitationException(
                    'EMPLOYEE_NOT_ACTIVE',
                    422,
                    'Employee is not eligible to accept an invitation.',
                );
            }

            if (! $this->employeeEmailIsCurrent($employee, $invitation)
                || ! hash_equals(
                    $this->emailDigest->normalizeEmail((string) $employee->email),
                    $this->emailDigest->normalizeEmail((string) $user->email),
                )) {
                return new EmployeeInvitationException(
                    'INVITATION_EMAIL_MISMATCH',
                    422,
                    'Invitation is not valid for this account.',
                );
            }

            $membership = DB::table('tenant_memberships')
                ->where('tenant_id', $tenant->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if ($membership !== null && $membership->role === 'owner') {
                return new EmployeeInvitationException(
                    'INVITATION_INVALID',
                    403,
                    'Owner accounts cannot use employee self-service.',
                );
            }

            $employeeLink = $this->links->activeForEmployee($tenant, (string) $employee->getKey(), true);
            $userLink = $this->links->activeForUser($tenant, $user, true);

            if ($employeeLink !== null || $userLink !== null) {
                return new EmployeeInvitationException(
                    'EMPLOYEE_ACCOUNT_ALREADY_LINKED',
                    409,
                    'Employee account link already exists.',
                );
            }

            $now = now();
            if ($membership === null) {
                DB::table('tenant_memberships')->insert([
                    'tenant_id' => $tenant->getKey(),
                    'user_id' => $user->getKey(),
                    'role' => 'employee',
                    'status' => 'active',
                    'revoked_at' => null,
                    'revoked_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('tenant_memberships')
                    ->where('tenant_id', $tenant->getKey())
                    ->where('user_id', $user->getKey())
                    ->update([
                        'role' => 'employee',
                        'status' => 'active',
                        'revoked_at' => null,
                        'revoked_by_user_id' => null,
                        'updated_at' => $now,
                    ]);
            }

            EmployeeUserLink::query()->create([
                'tenant_id' => $tenant->getKey(),
                'employee_id' => $employee->getKey(),
                'user_id' => $user->getKey(),
                'effective_from' => $now->toDateString(),
                'created_by_user_id' => $user->getKey(),
            ]);

            $invitation->forceFill([
                'status' => EmployeeInvitation::STATUS_ACCEPTED,
                'claimed_user_id' => $user->getKey(),
                'accepted_at' => $now,
            ])->save();

            $this->cancelOutbox($tenant, $invitation, 'invitation_accepted');
            $this->outboxWriter->record($employee, $invitation, $user, 'invitation_accepted');

            return $invitation;
        });

        if ($result instanceof EmployeeInvitationException) {
            throw $result;
        }

        return $result;
    }

    private function lockEmployee(Tenant $tenant, string $employeeId): Employee
    {
        $employee = Employee::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($employeeId)
            ->lockForUpdate()
            ->first();

        if ($employee === null) {
            throw new EmployeeInvitationException('NOT_FOUND', 404, 'Employee was not found.');
        }

        return $employee;
    }

    private function invitationCandidate(Tenant $tenant, string $invitationId): EmployeeInvitation
    {
        $candidate = EmployeeInvitation::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($invitationId)
            ->first();

        if ($candidate === null) {
            throw new EmployeeInvitationException('NOT_FOUND', 404, 'Invitation was not found.');
        }

        return $candidate;
    }

    private function assertOwner(Tenant $tenant, User $user): void
    {
        $isOwner = $user->activeTenants()
            ->whereKey($tenant->getKey())
            ->wherePivot('role', 'owner')
            ->exists();

        if (! $isOwner) {
            throw new EmployeeInvitationException('FORBIDDEN', 403, 'This action is unauthorized.');
        }
    }

    private function assertEmployeeCanBeInvited(Employee $employee): void
    {
        if (! $this->employeeCanAccept($employee)) {
            throw new EmployeeInvitationException(
                'EMPLOYEE_NOT_ACTIVE',
                422,
                'Employee is not eligible for an invitation.',
            );
        }

        if (! is_string($employee->email) || filter_var($employee->email, FILTER_VALIDATE_EMAIL) === false) {
            throw new EmployeeInvitationException(
                'EMPLOYEE_EMAIL_REQUIRED',
                422,
                'Employee must have a valid email address.',
            );
        }
    }

    private function employeeCanAccept(Employee $employee): bool
    {
        return $employee->status === 'active' && $employee->deleted_at === null;
    }

    private function employeeEmailIsCurrent(Employee $employee, EmployeeInvitation $invitation): bool
    {
        return is_string($employee->email)
            && filter_var($employee->email, FILTER_VALIDATE_EMAIL) !== false
            && $this->emailDigest->matches(
                $employee->email,
                $invitation->recipient_email_hmac,
                $invitation->digest_key_version,
            );
    }

    private function hasPriorDelivery(Tenant $tenant, Employee $employee): bool
    {
        return DB::table('employee_invitation_events')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->exists();
    }

    private function assertDeliveryAllowance(Tenant $tenant, Employee $employee, string $deliveryKind): void
    {
        $now = now();
        $latest = DB::table('employee_invitation_events')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->orderByDesc('occurred_at')
            ->lockForUpdate()
            ->first(['occurred_at']);

        if ($latest !== null) {
            $lastIntentAt = Carbon::parse($latest->occurred_at);
            $cooldownUntil = $lastIntentAt->copy()->addSeconds(self::COOLDOWN_SECONDS);
            $cooldownRemaining = (float) $cooldownUntil->format('U.u') - (float) $now->format('U.u');

            if ($cooldownRemaining > 0) {
                throw new EmployeeInvitationException(
                    'INVITATION_RESEND_COOLDOWN',
                    429,
                    'Invitation delivery cooldown is active.',
                    (int) ceil($cooldownRemaining),
                );
            }
        }

        if (! in_array($deliveryKind, [
            EmployeeInvitation::DELIVERY_RESEND,
            EmployeeInvitation::DELIVERY_REINVITE,
        ], true)) {
            return;
        }

        $cutoff = $now->copy()->subHours(self::RESEND_WINDOW_HOURS);
        $recent = DB::table('employee_invitation_events')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->whereIn('delivery_kind', [
                EmployeeInvitation::DELIVERY_RESEND,
                EmployeeInvitation::DELIVERY_REINVITE,
            ])
            ->where('occurred_at', '>=', $cutoff)
            ->orderBy('occurred_at')
            ->lockForUpdate()
            ->get(['occurred_at']);

        if ($recent->count() >= self::RESEND_LIMIT) {
            $retryAt = Carbon::parse($recent->first()->occurred_at)
                ->addHours(self::RESEND_WINDOW_HOURS);
            $retryAfter = max(
                1,
                (int) ceil((float) $retryAt->format('U.u') - (float) $now->format('U.u')),
            );

            throw new EmployeeInvitationException(
                'INVITATION_RESEND_LIMIT',
                429,
                'Invitation resend limit has been reached.',
                $retryAfter,
            );
        }
    }

    private function assertPending(EmployeeInvitation $invitation): void
    {
        if ($invitation->status === EmployeeInvitation::STATUS_PENDING && $invitation->expires_at->isPast()) {
            throw new EmployeeInvitationException('INVITATION_EXPIRED', 409, 'Invitation has expired.');
        }

        if ($invitation->status !== EmployeeInvitation::STATUS_PENDING) {
            throw new EmployeeInvitationException(
                'CONFLICT',
                409,
                'Invitation is no longer pending.',
            );
        }
    }

    private function expire(
        Tenant $tenant,
        Employee $employee,
        EmployeeInvitation $invitation,
        ?User $actor,
        string $reason,
    ): void {
        $invitation->forceFill(['status' => EmployeeInvitation::STATUS_EXPIRED])->save();
        $this->cancelOutbox($tenant, $invitation, $reason);
        $this->outboxWriter->record($employee, $invitation, $actor, 'invitation_expired');
    }

    private function cancelForEmailChange(
        Employee $employee,
        EmployeeInvitation $invitation,
        ?User $actor,
    ): void {
        $invitation->forceFill([
            'status' => EmployeeInvitation::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ])->save();

        $tenant = Tenant::query()->whereKey($invitation->tenant_id)->firstOrFail();
        $this->cancelOutbox($tenant, $invitation, 'employee_email_changed');
        $this->outboxWriter->record(
            $employee,
            $invitation,
            $actor,
            'invitation_invalidated',
            ['reason_code' => 'employee_email_changed'],
        );
    }

    private function cancelOutbox(Tenant $tenant, EmployeeInvitation $invitation, string $reason): void
    {
        EmployeeInvitationOutbox::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('invitation_id', $invitation->getKey())
            ->whereIn('status', [
                EmployeeInvitationOutbox::STATUS_PENDING,
                EmployeeInvitationOutbox::STATUS_QUEUED,
                EmployeeInvitationOutbox::STATUS_PROCESSING,
            ])
            ->update([
                'status' => EmployeeInvitationOutbox::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'queue_job_id' => null,
                'processing_started_at' => null,
                'lease_expires_at' => null,
                'lease_token' => null,
                'updated_at' => now(),
            ]);
    }

    private function activeAcceptanceExists(Tenant $tenant, Employee $employee, User $user): bool
    {
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('role', 'employee')
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        $link = EmployeeUserLink::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->lockForUpdate()
            ->first();

        return $membership !== null && $link !== null;
    }

    private function invalidInvitation(): EmployeeInvitationException
    {
        return new EmployeeInvitationException(
            'INVITATION_INVALID',
            422,
            'Invitation is no longer valid.',
        );
    }

    private function isUserEmailUniquenessViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'users.email')
            || str_contains($message, 'users_email_unique');
    }
}
