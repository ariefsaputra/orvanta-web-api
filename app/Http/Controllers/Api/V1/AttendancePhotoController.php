<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\AttendancePhotoAccessEvent;
use App\Models\AttendanceRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendancePhotoController extends Controller
{
    public function show(
        Request $request,
        TenantContext $tenantContext,
        EmployeeUserLinkService $employeeLinks,
        string $record,
        string $event,
    ): StreamedResponse {
        $tenant = $tenantContext->current();
        $user = $request->user();
        if (! $user instanceof User) {
            abort(401);
        }

        $attendanceRecord = AttendanceRecord::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($record)
            ->firstOrFail();

        if (! $this->isOwner($user, $tenant)
            && ! $this->isSubject(
                $user,
                $tenant,
                $attendanceRecord->employee_id,
                $attendanceRecord->work_date->toDateString(),
                $employeeLinks,
            )) {
            abort(403);
        }

        $attendanceEvent = AttendanceEvent::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('attendance_record_id', $attendanceRecord->getKey())
            ->whereKey($event)
            ->whereIn('event_type', ['clocked_in', 'clocked_out'])
            ->with('photo')
            ->firstOrFail();
        $photo = $attendanceEvent->photo;
        if ($photo === null) {
            abort(404);
        }

        $mimeType = (string) $photo->mime_type;
        $extension = match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('Stored attendance image has an unsupported media type.'),
        };
        $stream = Storage::disk('hr-private')->readStream($photo->storage_path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Stored attendance image is unavailable.');
        }

        try {
            AttendancePhotoAccessEvent::query()->create([
                'tenant_id' => $tenant->getKey(),
                'attendance_photo_id' => $photo->getKey(),
                'actor_user_id' => $user->getKey(),
                'accessed_at' => now('UTC'),
            ]);
        } catch (\Throwable $exception) {
            fclose($stream);
            throw $exception;
        }

        return response()->stream(
            static function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            },
            200,
            [
                'Cache-Control' => 'private, no-store',
                'Content-Disposition' => 'attachment; filename="attendance-selfie.'.$extension.'"',
                'Content-Length' => (string) $photo->size_bytes,
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function isOwner(User $user, Tenant $tenant): bool
    {
        return $user->activeTenants()
            ->whereKey($tenant->getKey())
            ->wherePivot('role', 'owner')
            ->exists();
    }

    private function isSubject(
        User $user,
        Tenant $tenant,
        string $employeeId,
        string $workDate,
        EmployeeUserLinkService $employeeLinks,
    ): bool {
        $link = $employeeLinks->currentForUser($tenant, $user);

        return $link !== null
            && $link->employee_id === $employeeId
            && $link->effective_from->toDateString() <= $workDate;
    }
}
