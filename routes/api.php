<?php

use App\Http\Controllers\Api\V1\AttendanceDefaultConfigurationController;
use App\Http\Controllers\Api\V1\AttendanceLocationSettingsController;
use App\Http\Controllers\Api\V1\AttendancePhotoController;
use App\Http\Controllers\Api\V1\AttendancePolicyController;
use App\Http\Controllers\Api\V1\AttendanceReportController;
use App\Http\Controllers\Api\V1\AttendanceShiftController;
use App\Http\Controllers\Api\V1\AttendanceWorkScheduleController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CompanyProfileController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\EmployeeAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeAttendanceController;
use App\Http\Controllers\Api\V1\EmployeeAttendanceLocationAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeDocumentController;
use App\Http\Controllers\Api\V1\EmployeeImportController;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Http\Controllers\Api\V1\EmployeeInvitationRegistrationController;
use App\Http\Controllers\Api\V1\EmployeeLeaveRequestController;
use App\Http\Controllers\Api\V1\EmployeeOvertimeController;
use App\Http\Controllers\Api\V1\EmployeePayslipController;
use App\Http\Controllers\Api\V1\EmployeeSalaryController;
use App\Http\Controllers\Api\V1\EmployeeScheduleAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeSelfServiceController;
use App\Http\Controllers\Api\V1\EmployeeUserLinkController;
use App\Http\Controllers\Api\V1\EmploymentContractController;
use App\Http\Controllers\Api\V1\LeaveApprovalController;
use App\Http\Controllers\Api\V1\LeaveApprovalWorkflowController;
use App\Http\Controllers\Api\V1\LeaveBalanceController;
use App\Http\Controllers\Api\V1\LeaveTypeController;
use App\Http\Controllers\Api\V1\OperationalNotificationController;
use App\Http\Controllers\Api\V1\OvertimeController;
use App\Http\Controllers\Api\V1\PayrollWorkdayVersionController;
use App\Http\Controllers\Api\V1\PayslipController;
use App\Http\Controllers\Api\V1\PositionController;
use App\Http\Controllers\Api\V1\ReportSummaryController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\WorkLocationController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth')->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register']);
});

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/auth/email/verification-notification', [EmailVerificationController::class, 'resend'])
    ->middleware('throttle:auth-resend-verification');
Route::post(
    '/auth/employee-invitations/{invitation}/register',
    [EmployeeInvitationRegistrationController::class, 'register'],
)->middleware('throttle:employee-invitation-register');

Route::middleware(['auth:sanctum', 'account.active'])->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post(
        '/auth/employee-invitations/{invitation}/accept',
        [EmployeeInvitationRegistrationController::class, 'accept'],
    )->middleware(['verified', 'throttle:employee-invitation-accept']);
});

Route::middleware(['auth:sanctum', 'account.active', 'verified'])->group(function (): void {
    Route::get('/tenants', [TenantController::class, 'index']);
    Route::get('/tenants/current', [TenantController::class, 'current'])->middleware('tenant');
    Route::get('/attendance/records/{record}/events/{event}/photo', [AttendancePhotoController::class, 'show'])
        ->middleware(['tenant', 'throttle:attendance-photos', 'throttle:employee-self-service'])
        ->name('attendance.photo');
});

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'tenant.owner', 'throttle:hr-core'])
    ->group(function (): void {
        Route::get('/notifications/delivery-issues', [OperationalNotificationController::class, 'deliveryIssues']);
        Route::post('/payroll/payslips', [PayslipController::class, 'store']);
        Route::get('/payroll/payslips/{payslip}', [PayslipController::class, 'show']);
        Route::put('/payroll/payslips/{payslip}', [PayslipController::class, 'update']);
        Route::post('/payroll/payslips/{payslip}/publish', [PayslipController::class, 'publish']);
        Route::get('/payroll/payslips/{payslip}/pdf', [PayslipController::class, 'download']);
        Route::get('/payroll/schedules/{schedule}/workday-versions', [PayrollWorkdayVersionController::class, 'index']);
        Route::post('/payroll/schedules/{schedule}/workday-versions', [PayrollWorkdayVersionController::class, 'store']);
        Route::get('/payroll/employees/{employee}/salary-history', [EmployeeSalaryController::class, 'index']);
        Route::post('/payroll/employees/{employee}/salary-history', [EmployeeSalaryController::class, 'store']);
        Route::get('/overtime/approval-workflow', [OvertimeController::class, 'workflow']);
        Route::put('/overtime/approval-workflow', [OvertimeController::class, 'updateWorkflow']);
        Route::post('/overtime/requests', [OvertimeController::class, 'store']);
        Route::post('/overtime/requests/{overtime}/decision', [OvertimeController::class, 'decide']);
        Route::post('/overtime/requests/{overtime}/cancel', [OvertimeController::class, 'cancel']);
        Route::get('/leave/types', [LeaveTypeController::class, 'index']);
        Route::post('/leave/types', [LeaveTypeController::class, 'store']);
        Route::get('/leave/types/{leaveType}', [LeaveTypeController::class, 'show']);
        Route::patch('/leave/types/{leaveType}', [LeaveTypeController::class, 'update']);
        Route::get('/leave/approval-workflow', [LeaveApprovalWorkflowController::class, 'show']);
        Route::put('/leave/approval-workflow', [LeaveApprovalWorkflowController::class, 'update']);
        Route::get('/leave/employees/{employee}/balances', [LeaveBalanceController::class, 'index']);
        Route::put('/leave/employees/{employee}/balances/{leaveType}/{year}', [LeaveBalanceController::class, 'allocate'])
            ->whereNumber('year');
        Route::post('/leave/requests/{leaveRequest}/decision', [LeaveApprovalController::class, 'decide']);
        Route::post('/leave/requests/{leaveRequest}/steps/{stepOrder}/reassignment', [LeaveApprovalController::class, 'reassign'])
            ->whereNumber('stepOrder');

        Route::put('/attendance/settings', [AttendancePolicyController::class, 'update']);

        Route::patch('/attendance/shifts/{shift}', [AttendanceShiftController::class, 'update']);

        Route::patch('/attendance/schedules/{schedule}', [AttendanceWorkScheduleController::class, 'update']);

        Route::get('/attendance/employee-invitations', [EmployeeInvitationController::class, 'index'])
            ->middleware('throttle:employee-invitations');
        Route::post('/attendance/employee-invitations', [EmployeeInvitationController::class, 'store'])
            ->middleware('throttle:employee-invitations');
        Route::get('/attendance/employee-invitations/{invitation}', [EmployeeInvitationController::class, 'show'])
            ->middleware('throttle:employee-invitations');
        Route::post(
            '/attendance/employee-invitations/{invitation}/resend',
            [EmployeeInvitationController::class, 'resend'],
        )->middleware('throttle:employee-invitations');
        Route::post(
            '/attendance/employee-invitations/{invitation}/cancel',
            [EmployeeInvitationController::class, 'cancel'],
        )->middleware('throttle:employee-invitations');
        Route::post(
            '/attendance/employee-links/{link}/revoke',
            [EmployeeUserLinkController::class, 'revoke'],
        )->middleware('throttle:employee-invitations');

        Route::put('/company-profile', [CompanyProfileController::class, 'update']);

        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::match(['put', 'patch'], '/departments/{department}', [DepartmentController::class, 'update']);

        Route::post('/positions', [PositionController::class, 'store']);
        Route::match(['put', 'patch'], '/positions/{position}', [PositionController::class, 'update']);

        Route::match(['put', 'patch'], '/work-locations/{workLocation}', [WorkLocationController::class, 'update']);

        Route::get('/employees/import/template', [EmployeeImportController::class, 'template'])
            ->middleware('throttle:hr-core-files');
        Route::post('/employees/import', [EmployeeImportController::class, 'import'])
            ->middleware('throttle:hr-core-files');
        Route::match(['put', 'patch'], '/employees/{employee}', [EmployeeController::class, 'update']);
        Route::patch('/employees/{employee}/status', [EmployeeController::class, 'updateStatus']);
        Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy']);
        Route::post('/employees/{employee}/photo', [EmployeeController::class, 'storePhoto'])
            ->middleware('throttle:hr-core-files');
        Route::delete('/employees/{employee}/photo', [EmployeeController::class, 'deletePhoto']);

        Route::post('/employees/{employee}/assignments', [EmployeeAssignmentController::class, 'store']);
        Route::post('/employees/{employee}/contracts', [EmploymentContractController::class, 'store']);
        Route::get('/employees/{employee}/contracts/{contract}', [EmploymentContractController::class, 'show']);
        Route::match(['put', 'patch'], '/employees/{employee}/contracts/{contract}', [EmploymentContractController::class, 'update']);

        Route::post('/employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])
            ->middleware('throttle:hr-core-files');
        Route::get('/employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'show']);
        Route::get('/employees/{employee}/documents/{document}/download', [EmployeeDocumentController::class, 'download']);
        Route::post('/employees/{employee}/documents/{document}/archive', [EmployeeDocumentController::class, 'archive']);

        Route::post('/company-profile/logo', [CompanyProfileController::class, 'storeLogo'])
            ->middleware('throttle:hr-core-files');
        Route::get('/company-profile/logo', [CompanyProfileController::class, 'downloadLogo']);
        Route::delete('/company-profile/logo', [CompanyProfileController::class, 'deleteLogo']);
    });

Route::post('/employees', [EmployeeController::class, 'store'])
    ->middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'throttle:hr-core']);
Route::get('/employees', [EmployeeController::class, 'index'])
    ->middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'can:view-employees', 'throttle:hr-core']);

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'can:view-employees', 'throttle:hr-core'])
    ->group(function (): void {
        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::get('/positions', [PositionController::class, 'index']);
        Route::get('/attendance/records', [AttendanceReportController::class, 'index']);
        Route::get('/leave/requests', [LeaveApprovalController::class, 'index']);
        Route::get('/leave/requests/{leaveRequest}', [LeaveApprovalController::class, 'show']);
        Route::get('/overtime/requests', [OvertimeController::class, 'index']);
        Route::get('/overtime/requests/{overtime}', [OvertimeController::class, 'show']);
        Route::get('/company-profile', [CompanyProfileController::class, 'show']);
        Route::get('/attendance/settings', [AttendancePolicyController::class, 'show']);
        Route::get('/payroll/payslips', [PayslipController::class, 'index']);
        Route::get('/employees/{employee}', [EmployeeController::class, 'show']);
        Route::get('/employees/{employee}/assignments', [EmployeeAssignmentController::class, 'index']);
        Route::get('/employees/{employee}/contracts', [EmploymentContractController::class, 'index']);
        Route::get('/employees/{employee}/documents', [EmployeeDocumentController::class, 'index']);
        Route::get('/employees/{employee}/photo', [EmployeeController::class, 'downloadPhoto']);
        Route::get('/departments/{department}', [DepartmentController::class, 'show']);
        Route::get('/positions/{position}', [PositionController::class, 'show']);
        Route::get('/work-locations/{workLocation}', [WorkLocationController::class, 'show']);
    });

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'can:manage-attendance-configuration', 'throttle:hr-core'])
    ->group(function (): void {
        Route::get('/attendance/default-configurations', [AttendanceDefaultConfigurationController::class, 'index']);
        Route::post('/attendance/default-configurations', [AttendanceDefaultConfigurationController::class, 'store']);
        Route::get('/work-locations', [WorkLocationController::class, 'index']);
        Route::post('/work-locations', [WorkLocationController::class, 'store']);
        Route::get('/attendance/locations/{workLocation}/settings', [AttendanceLocationSettingsController::class, 'show']);
        Route::put('/attendance/locations/{workLocation}/settings', [AttendanceLocationSettingsController::class, 'update']);
        Route::get('/attendance/shifts', [AttendanceShiftController::class, 'index']);
        Route::post('/attendance/shifts', [AttendanceShiftController::class, 'store']);
        Route::get('/attendance/shifts/{shift}', [AttendanceShiftController::class, 'show']);
        Route::get('/attendance/schedules', [AttendanceWorkScheduleController::class, 'index']);
        Route::post('/attendance/schedules', [AttendanceWorkScheduleController::class, 'store']);
        Route::get('/attendance/schedules/{schedule}', [AttendanceWorkScheduleController::class, 'show']);
        Route::get('/attendance/employees/{employee}/schedule-assignments', [EmployeeScheduleAssignmentController::class, 'index']);
        Route::post('/attendance/employees/{employee}/schedule-assignments', [EmployeeScheduleAssignmentController::class, 'store']);
        Route::post('/attendance/employees/{employee}/work-location-assignments', [EmployeeAttendanceLocationAssignmentController::class, 'store']);
    });

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'throttle:hr-core'])
    ->group(function (): void {
        Route::get('/reports/dashboard', [ReportSummaryController::class, 'dashboard'])->name('reports.dashboard');
        Route::get('/reports/employees/active', [ReportSummaryController::class, 'activeEmployees'])->name('reports.employees.active');
        Route::get('/reports/attendance/daily', [ReportSummaryController::class, 'daily'])->name('reports.attendance.daily');
        Route::get('/reports/attendance/monthly', [ReportSummaryController::class, 'monthly'])->name('reports.attendance.monthly');
        Route::get('/reports/leave', [ReportSummaryController::class, 'leave'])->name('reports.leave');
        Route::get('/reports/payslips', [ReportSummaryController::class, 'payslips'])->name('reports.payslips');
    });

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'throttle:employee-self-service'])
    ->group(function (): void {
        Route::get('/notifications', [OperationalNotificationController::class, 'index']);
        Route::patch('/notifications/{notification}/read', [OperationalNotificationController::class, 'markRead']);
    });

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'tenant', 'tenant.employee', 'throttle:employee-self-service'])
    ->group(function (): void {
        Route::get('/payroll/me/payslips', [EmployeePayslipController::class, 'index']);
        Route::get('/payroll/me/payslips/{payslip}', [EmployeePayslipController::class, 'show']);
        Route::get('/payroll/me/payslips/{payslip}/pdf', [EmployeePayslipController::class, 'download']);
        Route::get('/overtime/me/requests', [EmployeeOvertimeController::class, 'index']);
        Route::post('/overtime/me/requests', [EmployeeOvertimeController::class, 'store']);
        Route::get('/overtime/me/requests/{overtime}', [EmployeeOvertimeController::class, 'show']);
        Route::post('/overtime/me/requests/{overtime}/cancel', [EmployeeOvertimeController::class, 'cancel']);
        Route::get('/leave/me/types', [LeaveTypeController::class, 'activeForEmployee']);
        Route::get('/leave/me/balances', [LeaveBalanceController::class, 'mine']);
        Route::get('/leave/me/requests', [EmployeeLeaveRequestController::class, 'index']);
        Route::post('/leave/me/requests', [EmployeeLeaveRequestController::class, 'store']);
        Route::get('/leave/me/requests/{leaveRequest}', [EmployeeLeaveRequestController::class, 'show']);
        Route::post('/leave/me/requests/{leaveRequest}/cancel', [EmployeeLeaveRequestController::class, 'cancel']);

        Route::get('/attendance/me/profile', [EmployeeSelfServiceController::class, 'profile']);
        Route::get('/attendance/me/account-link', [EmployeeSelfServiceController::class, 'accountLinkStatus']);
        Route::get('/attendance/me/today', [EmployeeAttendanceController::class, 'today']);
        Route::get('/attendance/me/records', [EmployeeAttendanceController::class, 'index']);
        Route::post('/attendance/me/clock-in', [EmployeeAttendanceController::class, 'clockIn'])
            ->middleware(['throttle:attendance-clock', 'throttle:attendance-photos']);
        Route::post('/attendance/me/clock-out', [EmployeeAttendanceController::class, 'clockOut'])
            ->middleware(['throttle:attendance-clock', 'throttle:attendance-photos']);
    });
