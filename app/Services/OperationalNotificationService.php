<?php

namespace App\Services;

use App\Jobs\SendOperationalNotificationEmail;
use App\Models\CompanyProfile;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApprovalStep;
use App\Models\OperationalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\OperationalNotificationMail;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Services\Authentication\EmailOutboxQueue;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

class OperationalNotificationService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeUserLinkService $links,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly EmailOutboxQueue $queue,
    ) {}

    /** @param array<string, mixed> $details */
    public function forOwner(Tenant $tenant, string $employeeId, int $userId, string $event, string $subjectId, array $details): void
    {
        $user = User::query()->find($userId);
        $reason = $this->eligibilityFailure($tenant, $employeeId, $user, 'owner');
        $this->record($tenant, $employeeId, $user, 'owner', $event, $subjectId, $details, $reason);
    }

    /** @param array<string, mixed> $details */
    public function forEmployee(Tenant $tenant, string $employeeId, string $event, string $subjectId, array $details): void
    {
        $link = $this->links->activeForEmployee($tenant, $employeeId);
        $user = $link === null ? null : User::query()->find($link->user_id);
        $reason = $this->eligibilityFailure($tenant, $employeeId, $user, 'employee');
        $this->record($tenant, $employeeId, $user, 'employee', $event, $subjectId, $details, $reason);
    }

    public function inbox(User $user, int $perPage): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize('viewAny', OperationalNotification::class);
        $tenant = $this->tenantContext->current();
        $membership = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)->where('status', 'active')->first();
        abort_if($membership === null, 403);
        $query = OperationalNotification::query()->where('tenant_id', $tenant->id)
            ->where('recipient_user_id', $user->id)->where('recipient_role', $membership->role);
        if ($membership->role === 'employee') {
            $link = $this->links->currentForUser($tenant, $user);
            abort_if($link === null, 403);
            abort_if($this->eligibilityFailure($tenant, $link->employee_id, $user, 'employee') !== null, 403);
            $query->where('employee_id', $link->employee_id);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
    }

    public function markRead(User $user, string $id): OperationalNotification
    {
        $tenant = $this->tenantContext->current();
        $notification = OperationalNotification::query()->where('tenant_id', $tenant->id)
            ->where('recipient_user_id', $user->id)->findOrFail($id);
        Gate::forUser($user)->authorize('view', $notification);
        if ($notification->read_at === null) {
            OperationalNotification::query()->whereKey($notification->id)->whereNull('read_at')->update(['read_at' => now('UTC')]);
        }

        return $notification->refresh();
    }

    public function deliveryIssues(User $user, int $perPage): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize('viewDeliveryIssues', OperationalNotification::class);

        return OperationalNotification::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->whereIn('email_status', ['skipped', 'failed'])->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage)->withQueryString();
    }

    public function deliverEmail(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $notification = OperationalNotification::query()->lockForUpdate()->findOrFail($id);
            if ($notification->email_status !== 'queued') {
                return;
            }
            $tenant = Tenant::query()->findOrFail($notification->tenant_id);
            $user = User::query()->find($notification->recipient_user_id);
            $reason = $this->eligibilityFailure($tenant, $notification->employee_id, $user, $notification->recipient_role);
            if ($reason === null && $notification->event_type === 'leave_approval_needed') {
                if (! isset($notification->details['step_order']) || ! is_numeric($notification->details['step_order'])) {
                    throw new LogicException('Approval notification step order is invalid.');
                }
                $request = LeaveRequest::query()->where('tenant_id', $tenant->id)->whereKey($notification->subject_id)->first();
                $step = LeaveRequestApprovalStep::query()->where('tenant_id', $tenant->id)
                    ->where('leave_request_id', $notification->subject_id)->where('status', 'pending')->orderBy('step_order')->first();
                if ($request === null || $request->status !== 'pending' || $step === null
                    || (int) $step->approver_user_id !== $notification->recipient_user_id
                    || (int) $step->step_order !== (int) $notification->details['step_order']) {
                    $reason = 'approval_no_longer_current';
                }
            }
            if ($reason !== null) {
                $notification->update(['email_status' => 'skipped', 'email_error_code' => $reason]);
                Log::warning('Operational notification email skipped.', ['notification_id' => $id, 'error_code' => $reason]);

                return;
            }
            try {
                $user->notify(new OperationalNotificationMail);
            } catch (Throwable) {
                Log::warning('Operational notification email attempt failed.', [
                    'notification_id' => $id,
                    'error_code' => 'email_delivery_failed',
                ]);
                throw new RuntimeException('Operational notification email delivery failed.');
            }
            $notification->update(['email_status' => 'sent', 'email_sent_at' => now('UTC'), 'email_error_code' => null]);
        });
    }

    public function eligibilityFailure(Tenant $tenant, string $employeeId, ?User $user, string $role): ?string
    {
        if ($user === null || ! $user->isActive() || ! $user->hasVerifiedEmail()) {
            return 'recipient_unavailable';
        }
        $member = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->where('user_id', $user->id)
            ->where('status', 'active')->where('role', $role)->exists();
        if (! $member) {
            return 'membership_unavailable';
        }
        if ($role === 'employee') {
            $link = $this->links->currentForUser($tenant, $user);
            if ($link === null || $link->employee_id !== $employeeId) {
                return 'employee_link_unavailable';
            }
            $profile = CompanyProfile::query()->where('tenant_id', $tenant->id)->first();
            if ($profile === null || ! is_string($profile->timezone) || ! $this->timeResolver->isValidIanaTimezone($profile->timezone)) {
                return 'company_timezone_unavailable';
            }
            if ($link->effective_from->toDateString() > now($profile->timezone)->toDateString()) {
                return 'employee_link_not_yet_effective';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $details */
    private function record(Tenant $tenant, string $employeeId, ?User $user, string $role, string $event, string $subjectId, array $details, ?string $reason): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Notifications must be recorded within the business transaction.');
        }
        $notification = OperationalNotification::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employeeId,
            'recipient_user_id' => $reason === null ? $user->id : null,
            'recipient_role' => $role, 'event_type' => $event, 'subject_id' => $subjectId,
            'details' => $details, 'email_status' => $reason === null ? 'queued' : 'skipped', 'email_error_code' => $reason,
        ]);
        if ($reason !== null) {
            Log::warning('Operational notification recipient unavailable.', ['notification_id' => $notification->id, 'error_code' => $reason]);

            return;
        }
        $jobId = $this->queue->connection()->push(new SendOperationalNotificationEmail($notification->id));
        if (! is_numeric($jobId) || (int) $jobId < 1) {
            throw new LogicException('Notification email queue did not return a valid job ID.');
        }
    }
}
