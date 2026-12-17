<?php

namespace App\Http\Controllers;

use App\Http\Requests\Api\V1\AttendanceDefaultConfigurationRequest;
use App\Models\AttendanceDefaultConfiguration;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceLocationAssignment;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\AttendanceDefaultConfigurationService;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Services\HrCore\EmployeeService;
use App\Services\ReportSummaryService;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PortalController extends Controller
{
    public function login(Request $request): Response|RedirectResponse
    {
        if ($request->user() instanceof User && $this->canAccessPortal($request->user())) {
            return redirect()->route('portal.dashboard');
        }

        return Inertia::render('Portal/Login', [
            'loginUrl' => route('portal.authenticate'),
        ]);
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $credentials['email'] = Str::lower(trim($credentials['email']));
        $remember = $request->boolean('remember');
        unset($credentials['remember']);

        if (! Auth::attemptWhen($credentials, fn (User $user): bool => $this->canAccessPortal($user), $remember)) {
            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak sesuai, atau akun tidak memiliki akses portal.',
            ]);
        }

        $request->session()->regenerate();

        return redirect()->route('portal.dashboard');
    }

    public function dashboard(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->canAccessPortal($user), 403);

        return $this->renderPage($request, 'Dashboard', [
            'dashboard' => app(ReportSummaryService::class)->dashboard($user),
        ]);
    }

    public function employees(Request $request, EmployeeService $service, TenantContext $tenantContext): HttpResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->canAccessPortal($user), 403);
        $input = $request->validate([
            'tenant' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $tenants = $user->activeTenants()->wherePivotIn('role', ['owner', 'hr'])
            ->orderBy('tenants.name')->get();
        $tenantId = $input['tenant'] ?? ($tenants->count() === 1 ? $tenants->first()->id : null);
        $tenant = $tenantId === null ? null : $tenants->firstWhere('id', $tenantId);
        abort_if($tenantId !== null && $tenant === null, 404);
        $employees = null;
        if ($tenant !== null) {
            $tenantContext->set($tenant);
            $employees = $service->employees(isset($input['search']) ? ['search' => $input['search']] : [])
                ->through(function (Employee $employee) use ($tenant): array {
                    $assignment = $employee->assignments->first(fn ($item) => $item->effective_from->toDateString() <= today()->toDateString()
                        && ($item->effective_to === null || $item->effective_to->toDateString() >= today()->toDateString()));

                    return [
                        'id' => $employee->id,
                        'employee_number' => $employee->employee_number,
                        'first_name' => $employee->first_name,
                        'last_name' => $employee->last_name,
                        'display_name' => $employee->display_name,
                        'email' => $employee->email,
                        'phone' => $employee->phone,
                        'birth_date' => $employee->birth_date?->toDateString(),
                        'gender' => $employee->gender,
                        'address' => $employee->address,
                        'join_date' => $employee->join_date?->toDateString(),
                        'status' => $employee->status,
                        'department' => $assignment?->department?->name,
                        'position' => $assignment?->position?->name,
                        'profile_url' => route('portal.employees.profile', [$tenant->id, $employee->id]),
                        'update_url' => route('portal.employees.update', [$tenant->id, $employee->id]),
                        'status_url' => route('portal.employees.status', [$tenant->id, $employee->id]),
                        'destroy_url' => route('portal.employees.destroy', [$tenant->id, $employee->id]),
                    ];
                });
        }

        return $this->renderPage($request, 'Employees', [
            'tenants' => $tenants->map(fn ($item) => ['id' => $item->id, 'name' => $item->name, 'role' => $item->pivot->role]),
            'selectedTenantId' => $tenant?->id,
            'canEdit' => $tenant?->pivot->role === 'owner',
            'createUrl' => $tenant ? route('portal.employees.store', $tenant->id) : null,
            'employees' => $employees,
            'search' => $input['search'] ?? '',
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function employeeProfile(Request $request, string $tenant, string $employee, EmployeeService $service, TenantContext $tenantContext, ScheduleTimeResolver $timeResolver): HttpResponse
    {
        $company = $tenantContext->current();
        $employee = $service->employee($employee);
        $currentAssignment = $employee->assignments->first(fn ($item) => $item->effective_from->toDateString() <= today()->toDateString()
            && ($item->effective_to === null || $item->effective_to->toDateString() >= today()->toDateString()));
        $assignments = EmployeeAttendanceLocationAssignment::query()
            ->where('tenant_id', $company->id)->where('employee_id', $employee->id)
            ->with('workLocation')->orderByDesc('effective_from')->get();
        $locations = WorkLocation::query()->where('tenant_id', $company->id)->where('is_active', true)
            ->whereNotNull('latitude')->whereNotNull('longitude')->where('geofence_radius_meters', '>', 0)
            ->with('attendanceSettings')->orderBy('name')->get()
            ->filter(fn (WorkLocation $location): bool => $location->attendanceSettings !== null
                && $timeResolver->isValidIanaTimezone($location->attendanceSettings->timezone))
            ->map(fn (WorkLocation $location): array => [
                'id' => $location->id,
                'name' => $location->name,
                'timezone' => $location->attendanceSettings->timezone,
            ])->values();
        $canManage = $company->pivot->role === 'owner' && app()->environment(['local', 'testing']);
        $canAssign = $canManage && $employee->status === 'active';

        return $this->renderPage($request, 'EmployeeProfile', [
            'companyName' => $company->name,
            'backUrl' => route('portal.employees', ['tenant' => $company->id]),
            'employee' => [
                'name' => $employee->display_name ?: trim($employee->first_name.' '.$employee->last_name),
                'employee_number' => $employee->employee_number,
                'email' => $employee->email,
                'phone' => $employee->phone,
                'join_date' => $employee->join_date?->toDateString(),
                'status' => $employee->status,
                'department' => $currentAssignment?->department?->name,
                'position' => $currentAssignment?->position?->name,
                'primary_location' => $currentAssignment?->workLocation?->name,
            ],
            'assignments' => $assignments->map(fn (EmployeeAttendanceLocationAssignment $item): array => [
                'id' => $item->id,
                'location' => $item->workLocation?->name,
                'effective_from' => $item->effective_from->toDateString(),
                'effective_to' => $item->effective_to?->toDateString(),
                'archived' => $item->archived_at !== null,
                'archive_url' => $canManage && $item->archived_at === null
                    ? route('portal.employees.additional-location.archive', [$company->id, $employee->id, $item->id]) : null,
            ]),
            'locations' => $canAssign ? $locations : [],
            'canAssign' => $canAssign,
            'isLocalEnvironment' => app()->environment(['local', 'testing']),
            'assignUrl' => $canAssign ? route('portal.employees.additional-location', [$company->id, $employee->id]) : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function organization(Request $request): Response
    {
        return $this->renderPage($request, 'Organization');
    }

    public function attendance(Request $request): Response
    {
        return $this->renderPage($request, 'Attendance');
    }

    public function leave(Request $request): Response
    {
        return $this->renderPage($request, 'Leave');
    }

    public function overtime(Request $request): Response
    {
        return $this->renderPage($request, 'Overtime');
    }

    public function payroll(Request $request): Response
    {
        return $this->renderPage($request, 'Payroll');
    }

    public function reports(Request $request): Response
    {
        return $this->renderPage($request, 'Reports');
    }

    public function settings(Request $request, TenantContext $tenantContext, AttendanceDefaultConfigurationService $configurations, ScheduleTimeResolver $timeResolver): HttpResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->canAccessPortal($user), 403);
        $input = $request->validate(['tenant' => ['nullable', 'uuid']]);
        $tenants = $user->activeTenants()->wherePivotIn('role', ['owner', 'hr'])
            ->orderBy('tenants.name')->get();
        $tenantId = $input['tenant'] ?? ($tenants->count() === 1 ? $tenants->first()->id : null);
        $tenant = $tenantId === null ? null : $tenants->firstWhere('id', $tenantId);
        abort_if($tenantId !== null && $tenant === null, 404);
        $canManage = $tenant?->pivot->role === 'owner';
        $overview = null;
        $locations = [];
        $schedules = [];
        if ($canManage) {
            $tenantContext->set($tenant);
            $config = $configurations->overview();
            $format = fn (?AttendanceDefaultConfiguration $item): ?array => $item === null ? null : [
                'location' => $item->workLocation->name,
                'schedule' => $item->workSchedule->name,
                'timezone' => $item->company_timezone,
                'effective_from' => $item->effective_from->toDateString(),
            ];
            $overview = [
                'active' => $format($config['active']),
                'upcoming' => $format($config['upcoming']),
                'next_effective_from' => $config['next_effective_from'],
            ];
            $locations = WorkLocation::query()->where('tenant_id', $tenant->id)->where('is_active', true)
                ->whereNotNull('latitude')->whereNotNull('longitude')->where('geofence_radius_meters', '>', 0)
                ->with('attendanceSettings')->orderBy('name')->get()
                ->filter(fn (WorkLocation $location): bool => $location->attendanceSettings !== null
                    && $timeResolver->isValidIanaTimezone($location->attendanceSettings->timezone))
                ->map(fn (WorkLocation $location): array => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'timezone' => $location->attendanceSettings->timezone,
                ])->values();
            $schedules = AttendanceWorkSchedule::query()->where('tenant_id', $tenant->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'code']);
        }

        return $this->renderPage($request, 'Settings', [
            'tenants' => $tenants->map(fn ($item) => ['id' => $item->id, 'name' => $item->name, 'role' => $item->pivot->role]),
            'selectedTenantId' => $tenant?->id,
            'canManageDefaults' => $canManage,
            'defaultOverview' => $overview,
            'defaultLocations' => $locations,
            'defaultSchedules' => $schedules,
            'defaultUrl' => $canManage ? route('portal.settings.attendance-default', $tenant->id) : null,
            'workLocationUrl' => $canManage ? route('portal.settings.work-location.store', $tenant->id) : null,
            'reverseGeocodeUrl' => $canManage ? route('portal.settings.work-location.reverse', $tenant->id) : null,
            'mapsPublicKey' => $canManage ? config('services.overpass.maps_public_key') : null,
            'geocodingAvailable' => $canManage && filled(config('services.overpass.geocoding_key')),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function storeAttendanceDefault(AttendanceDefaultConfigurationRequest $request, string $tenant, AttendanceDefaultConfigurationService $configurations): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $configurations->create($request->validated(), $actor);

        return redirect()->route('portal.settings', ['tenant' => $tenant]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function canAccessPortal(User $user): bool
    {
        return $user->isActive()
            && $user->hasVerifiedEmail()
            && $user->activeTenants()->wherePivotIn('role', ['owner', 'hr'])->exists();
    }

    private function renderPage(Request $request, string $page, array $props = []): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->canAccessPortal($user), 403);

        return Inertia::render('Portal/'.$page, [
            'name' => $user->name,
            'logoutUrl' => route('portal.logout'),
            'navigation' => [
                'dashboard' => route('portal.dashboard'),
                'employees' => route('portal.employees'),
                'organization' => route('portal.organization'),
                'attendance' => route('portal.attendance'),
                'leave' => route('portal.leave'),
                'overtime' => route('portal.overtime'),
                'payroll' => route('portal.payroll'),
                'reports' => route('portal.reports'),
                'settings' => route('portal.settings'),
            ],
            ...$props,
        ]);
    }
}
