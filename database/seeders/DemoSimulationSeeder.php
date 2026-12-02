<?php

namespace Database\Seeders;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\CompanyProfile;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmployeeUserLink;
use App\Models\EmploymentContract;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApprovalStep;
use App\Models\LeaveRequestEvent;
use App\Models\LeaveType;
use App\Models\OperationalNotification;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\AttendanceCalculationService;
use App\Services\Attendance\AttendancePolicyService;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Services\Leave\LeaveBalanceService;
use App\Services\Leave\LeaveWorkflowService;
use App\Services\Overtime\OvertimeService;
use App\Services\Payroll\EmployeeSalaryService;
use App\Services\Payroll\PayrollWorkdayVersionService;
use App\Services\Payroll\PayslipService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoSimulationSeeder extends Seeder
{
    private const TENANT_ID = 'c0d0e112-a6d1-4ad7-8fd1-1b9f4b52a408';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo seeding is restricted to local and testing environments.');
        }

        if (Tenant::query()->whereKey(self::TENANT_ID)->exists()) {
            $this->command?->warn('Demo tenant already exists; no data was changed.');

            return;
        }

        $password = getenv('DEMO_SEED_PASSWORD');
        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException('Set DEMO_SEED_PASSWORD to a password of at least 12 characters.');
        }

        $emails = ['owner@orvanta-demo.invalid', 'employee1@orvanta-demo.invalid', 'employee2@orvanta-demo.invalid'];
        if (User::query()->whereIn('email', $emails)->exists()) {
            throw new RuntimeException('A demo email is already in use; no data was changed.');
        }

        DB::transaction(function () use ($password, $emails): void {
            $tenant = new Tenant;
            $tenant->id = self::TENANT_ID;
            $tenant->name = 'ORVANTA Demo (Simulation Only)';
            $tenant->save();
            CompanyProfile::query()->create([
                'tenant_id' => $tenant->id, 'company_code' => 'DEMO',
                'legal_name' => 'ORVANTA Demo (Simulation Only)', 'timezone' => 'Asia/Jakarta',
            ]);

            $owner = $this->createUser('Demo Owner', $emails[0], $password, $tenant, 'owner');
            $department = Department::query()->create([
                'tenant_id' => $tenant->id, 'code' => 'OPS', 'name' => 'Operasional', 'is_active' => true,
            ]);
            $position = Position::query()->create([
                'tenant_id' => $tenant->id, 'department_id' => $department->id,
                'code' => 'STAFF', 'name' => 'Staf Operasional', 'is_active' => true,
            ]);
            $location = WorkLocation::query()->create([
                'tenant_id' => $tenant->id, 'code' => 'DEMO-HQ', 'name' => 'Lokasi Demo Jakarta',
                'latitude' => -6.2, 'longitude' => 106.8167, 'geofence_radius_meters' => 250, 'is_active' => true,
            ]);
            AttendanceLocationSetting::query()->create([
                'tenant_id' => $tenant->id, 'work_location_id' => $location->id, 'timezone' => 'Asia/Jakarta',
            ]);
            $shift = AttendanceShift::query()->create([
                'tenant_id' => $tenant->id, 'code' => 'DAY', 'name' => 'Shift Siang',
                'kind' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
                'ends_next_day' => false, 'late_grace_minutes' => 5, 'early_departure_grace_minutes' => 5, 'is_active' => true,
            ]);
            $schedule = AttendanceWorkSchedule::query()->create([
                'tenant_id' => $tenant->id, 'code' => 'WEEKDAY', 'name' => 'Senin - Jumat', 'is_active' => true,
            ]);
            $days = [];
            foreach (range(1, 7) as $day) {
                $working = $day <= 5;
                $days[] = ['day_of_week' => $day, 'is_working_day' => $working];
                DB::table('attendance_work_schedule_days')->insert([
                    'tenant_id' => $tenant->id, 'work_schedule_id' => $schedule->id, 'day_of_week' => $day,
                    'is_working_day' => $working, 'shift_id' => $working ? $shift->id : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $effective = now('Asia/Jakarta')->subYears(2)->startOfYear()->toDateString();
            app(TenantContext::class)->set($tenant);
            app(PayrollWorkdayVersionService::class)->create($owner, $schedule->id, [
                'effective_date' => $effective, 'days' => $days,
            ]);
            $workflow = app(LeaveWorkflowService::class);
            $leaveType = $workflow->createLeaveType($tenant, $owner, [
                'code' => 'ANNUAL', 'name' => 'Cuti Tahunan Demo', 'tracks_balance' => true,
            ]);
            $workflow->replaceWorkflow($tenant, $owner, [$owner->id]);
            $overtime = app(OvertimeService::class);
            $overtime->replaceWorkflow($tenant, $owner, [$owner->id]);

            foreach (['Andi', 'Budi'] as $index => $name) {
                $user = $this->createUser("Demo {$name}", $emails[$index + 1], $password, $tenant, 'employee');
                $employee = Employee::query()->create([
                    'tenant_id' => $tenant->id, 'employee_number' => sprintf('DEMO-%03d', $index + 1),
                    'first_name' => $name, 'last_name' => 'Demo', 'email' => $user->email,
                    'join_date' => $effective, 'status' => 'active',
                ]);
                EmployeeUserLink::query()->create([
                    'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $user->id,
                    'effective_from' => $effective, 'created_by_user_id' => $owner->id,
                ]);
                $assignment = EmployeeAssignment::query()->create([
                    'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'department_id' => $department->id,
                    'position_id' => $position->id, 'work_location_id' => $location->id, 'effective_from' => $effective,
                ]);
                EmploymentContract::query()->create([
                    'tenant_id' => $tenant->id, 'employee_id' => $employee->id,
                    'contract_number' => sprintf('DEMO-CONTRACT-%03d', $index + 1),
                    'contract_type' => 'permanent', 'start_date' => $effective, 'status' => 'active',
                ]);
                $scheduleAssignment = EmployeeScheduleAssignment::query()->create([
                    'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'work_schedule_id' => $schedule->id,
                    'effective_from' => $effective, 'created_by_user_id' => $owner->id,
                ]);
                app(LeaveBalanceService::class)->allocate($tenant, $owner, $employee->id, $leaveType->id, (int) now('Asia/Jakarta')->year, 12);
                app(EmployeeSalaryService::class)->create($owner, $employee->id, [
                    'effective_date' => $effective, 'monthly_amount' => '5000000.00',
                ]);
                app(PayslipService::class)->create($owner, [
                    'employee_id' => $employee->id, 'period' => now('Asia/Jakarta')->subMonthNoOverflow()->format('Y-m'),
                    'allowances' => [], 'deductions' => [],
                ]);
                $this->attendanceHistory($tenant, $employee, $user, $assignment, $scheduleAssignment, $schedule, $shift, $location);
                $this->leaveRequest($tenant, $employee, $user, $owner, $leaveType);
                $overtime->create($tenant, $user, [
                    'planned_start_at' => now('UTC')->addDays(3)->setTime(10, 0)->toIso8601String(),
                    'planned_end_at' => now('UTC')->addDays(3)->setTime(12, 0)->toIso8601String(),
                    'reason' => 'Simulasi lembur',
                ], false);
            }
        });

        $this->command?->info('Demo tenant created. No notification emails or jobs were generated.');
    }

    private function leaveRequest(Tenant $tenant, Employee $employee, User $user, User $owner, LeaveType $type): void
    {
        $date = now('Asia/Jakarta')->toDateString();
        $request = LeaveRequest::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'requested_by_user_id' => $user->id, 'start_date' => $date, 'end_date' => $date,
            'reason' => 'Simulasi cuti', 'status' => 'pending', 'submitted_at' => now('UTC'),
            'workflow_snapshot' => ['steps' => [['step_order' => 1, 'approver_user_id' => $owner->id]]],
        ]);
        app(LeaveBalanceService::class)->reserve($tenant, $request, $type);
        LeaveRequestApprovalStep::query()->create([
            'tenant_id' => $tenant->id, 'leave_request_id' => $request->id,
            'step_order' => 1, 'approver_user_id' => $owner->id, 'status' => 'pending',
        ]);
        LeaveRequestEvent::query()->create([
            'tenant_id' => $tenant->id, 'leave_request_id' => $request->id, 'actor_user_id' => $user->id,
            'event_type' => 'submitted', 'created_at' => now('UTC'),
            'payload' => ['leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date, 'approval_step_count' => 1],
        ]);
        OperationalNotification::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'recipient_user_id' => $owner->id,
            'recipient_role' => 'owner', 'event_type' => 'leave_approval_needed', 'subject_id' => $request->id,
            'details' => ['step_order' => 1], 'email_status' => 'skipped', 'email_error_code' => 'demo_no_delivery',
        ]);
    }

    private function createUser(string $name, string $email, string $password, Tenant $tenant, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $email, 'password' => $password,
            'email_verified_at' => now(), 'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ])->save();
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return $user;
    }

    private function attendanceHistory(
        Tenant $tenant,
        Employee $employee,
        User $user,
        EmployeeAssignment $assignment,
        EmployeeScheduleAssignment $scheduleAssignment,
        AttendanceWorkSchedule $schedule,
        AttendanceShift $shift,
        WorkLocation $location,
    ): void {
        $date = now('Asia/Jakarta')->subDay()->startOfDay();
        while ($date->isoWeekday() > 5) {
            $date->subDay();
        }
        $workDate = $date->toDateString();
        $resolver = app(ScheduleTimeResolver::class);
        $start = $resolver->localDateTimeToUtc($workDate, '09:00', 'Asia/Jakarta');
        $end = $resolver->localDateTimeToUtc($workDate, '17:00', 'Asia/Jakarta');
        $policy = app(AttendancePolicyService::class)->forTenant($tenant);
        $calculations = app(AttendanceCalculationService::class);
        $arrival = $calculations->arrival($shift, $workDate, 'Asia/Jakarta', $start, $start);
        $departure = $calculations->departure($shift, $end, $start, $start, $end, [], 'fixed', $workDate, 'Asia/Jakarta', $policy->missing_clock_out_grace_minutes);
        $record = AttendanceRecord::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'work_date' => $workDate,
            'schedule_day_of_week' => $date->isoWeekday(), 'status' => 'completed',
            'employee_assignment_id' => $assignment->id, 'employee_schedule_assignment_id' => $scheduleAssignment->id,
            'work_schedule_id' => $schedule->id, 'shift_id' => $shift->id, 'work_location_id' => $location->id,
            'timezone' => 'Asia/Jakarta', 'location_latitude' => $location->latitude,
            'location_longitude' => $location->longitude, 'geofence_radius_meters' => $location->geofence_radius_meters,
            'shift_kind' => 'fixed', 'scheduled_start_at' => $start, 'scheduled_end_at' => $end,
            'rule_snapshot' => $calculations->snapshot($shift, [], [
                'max_gps_accuracy_meters' => (float) $policy->max_gps_accuracy_meters,
                'capture_freshness_seconds' => $policy->capture_freshness_seconds,
                'early_clock_in_minutes' => $policy->early_clock_in_minutes,
                'late_clock_in_cutoff_minutes' => $policy->late_clock_in_cutoff_minutes,
                'missing_clock_out_grace_minutes' => $policy->missing_clock_out_grace_minutes,
                'selfie_max_bytes' => $policy->selfie_max_bytes,
            ]),
            'clocked_in_at' => $start, 'clocked_out_at' => $end,
            'arrival_status' => $arrival['status'], 'late_minutes' => $arrival['late_minutes'],
            'departure_status' => $departure['status'], 'early_departure_minutes' => $departure['early_departure_minutes'],
            'worked_minutes' => $departure['worked_minutes'], 'unpaid_break_minutes' => $departure['unpaid_break_minutes'],
        ]);
        foreach ([
            ['scheduled', null, null, $start],
            ['clocked_in', 'clock_in', $user->id, $start],
            ['clocked_out', 'clock_out', $user->id, $end],
        ] as [$type, $slot, $actor, $time]) {
            AttendanceEvent::query()->create([
                'tenant_id' => $tenant->id, 'attendance_record_id' => $record->id,
                'event_type' => $type, 'punch_slot' => $slot, 'actor_user_id' => $actor, 'occurred_at' => $time,
                'metadata' => ['simulation' => true],
            ]);
        }
    }
}
