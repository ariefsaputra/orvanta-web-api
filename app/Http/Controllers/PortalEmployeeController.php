<?php

namespace App\Http\Controllers;

use App\Http\Requests\Api\V1\EmployeeRequest;
use App\Http\Requests\Api\V1\EmployeeStatusRequest;
use App\Services\Attendance\AdditionalLocationAssignmentService;
use App\Services\Attendance\AttendanceCommandException;
use App\Services\HrCore\EmployeeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PortalEmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $service) {}

    public function store(EmployeeRequest $request): RedirectResponse
    {
        $this->service->create($request->validated(), (string) $request->user()->getAuthIdentifier());

        return redirect()->route('portal.employees', ['tenant' => $request->route('tenant')]);
    }

    public function update(EmployeeRequest $request, string $tenant, string $employee): RedirectResponse
    {
        $this->service->update($employee, $request->validated(), (string) $request->user()->getAuthIdentifier());

        return redirect()->route('portal.employees', ['tenant' => $tenant]);
    }

    public function updateStatus(EmployeeStatusRequest $request, string $tenant, string $employee): RedirectResponse
    {
        $this->service->changeStatus($employee, $request->validated('status'), (string) $request->user()->getAuthIdentifier());

        return redirect()->route('portal.employees', ['tenant' => $tenant]);
    }

    public function destroy(Request $request, string $tenant, string $employee): RedirectResponse
    {
        $this->service->archive($employee, (string) $request->user()->getAuthIdentifier());

        return redirect()->route('portal.employees', ['tenant' => $tenant]);
    }

    public function assignAdditionalLocation(Request $request, string $tenant, string $employee, AdditionalLocationAssignmentService $service): RedirectResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        $attributes = $request->validate([
            'work_location_id' => ['required', 'uuid'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $service->create($employee, $attributes, (int) $request->user()->getAuthIdentifier());

        return redirect()->route('portal.employees.profile', [$tenant, $employee]);
    }

    public function archiveAdditionalLocation(Request $request, string $tenant, string $employee, string $assignment, AdditionalLocationAssignmentService $service): RedirectResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        try {
            $service->archive($employee, $assignment, (int) $request->user()->getAuthIdentifier());
        } catch (AttendanceCommandException $exception) {
            if ($exception->errorCode !== 'OPEN_OCCURRENCE_EXISTS') {
                throw $exception;
            }
            throw ValidationException::withMessages([
                'assignment' => 'Selesaikan absensi yang masih terbuka sebelum mengarsipkan penugasan.',
            ]);
        }

        return redirect()->route('portal.employees.profile', [$tenant, $employee]);
    }
}
