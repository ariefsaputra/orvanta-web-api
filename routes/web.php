<?php

use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PortalEmployeeController;
use App\Http\Controllers\PortalWorkLocationController;
use App\Http\Middleware\EnsureTenantOwner;
use App\Http\Middleware\ResolvePortalEmployeeTenant;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/portal', [PortalController::class, 'login'])->name('login');
Route::post('/portal', [PortalController::class, 'authenticate'])
    ->middleware('throttle:portal-login')
    ->name('portal.authenticate');
Route::get('/portal/dashboard', [PortalController::class, 'dashboard'])
    ->middleware('auth')
    ->name('portal.dashboard');
Route::get('/portal/karyawan', [PortalController::class, 'employees'])
    ->middleware('auth')
    ->name('portal.employees');
Route::middleware(['auth', ResolvePortalEmployeeTenant::class, 'throttle:hr-core'])
    ->prefix('/portal/karyawan/{tenant}')
    ->group(function (): void {
        Route::post('/', [PortalEmployeeController::class, 'store'])->name('portal.employees.store');
        Route::get('/{employee}/profil', [PortalController::class, 'employeeProfile'])->whereUuid('employee')->name('portal.employees.profile');
        Route::middleware(EnsureTenantOwner::class)->group(function (): void {
            Route::patch('/{employee}', [PortalEmployeeController::class, 'update'])->whereUuid('employee')->name('portal.employees.update');
            Route::patch('/{employee}/status', [PortalEmployeeController::class, 'updateStatus'])->whereUuid('employee')->name('portal.employees.status');
            Route::delete('/{employee}', [PortalEmployeeController::class, 'destroy'])->whereUuid('employee')->name('portal.employees.destroy');
            Route::post('/{employee}/lokasi-tambahan', [PortalEmployeeController::class, 'assignAdditionalLocation'])->whereUuid('employee')->name('portal.employees.additional-location');
            Route::delete('/{employee}/lokasi-tambahan/{assignment}', [PortalEmployeeController::class, 'archiveAdditionalLocation'])->whereUuid('employee')->whereUuid('assignment')->name('portal.employees.additional-location.archive');
        });
    });
Route::get('/portal/organisasi', [PortalController::class, 'organization'])
    ->middleware('auth')
    ->name('portal.organization');
Route::get('/portal/absensi', [PortalController::class, 'attendance'])
    ->middleware('auth')
    ->name('portal.attendance');
Route::get('/portal/cuti', [PortalController::class, 'leave'])
    ->middleware('auth')
    ->name('portal.leave');
Route::get('/portal/lembur', [PortalController::class, 'overtime'])
    ->middleware('auth')
    ->name('portal.overtime');
Route::get('/portal/penggajian', [PortalController::class, 'payroll'])
    ->middleware('auth')
    ->name('portal.payroll');
Route::get('/portal/laporan', [PortalController::class, 'reports'])
    ->middleware('auth')
    ->name('portal.reports');
Route::get('/portal/pengaturan', [PortalController::class, 'settings'])
    ->middleware('auth')
    ->name('portal.settings');
Route::post('/portal/pengaturan/{tenant}/absensi-default', [PortalController::class, 'storeAttendanceDefault'])
    ->middleware(['auth', ResolvePortalEmployeeTenant::class, EnsureTenantOwner::class, 'throttle:hr-core'])
    ->name('portal.settings.attendance-default');
Route::middleware(['auth', ResolvePortalEmployeeTenant::class, EnsureTenantOwner::class])
    ->prefix('/portal/pengaturan/{tenant}/lokasi-kerja')
    ->group(function (): void {
        Route::post('/', [PortalWorkLocationController::class, 'store'])->middleware('throttle:hr-core')->name('portal.settings.work-location.store');
        Route::post('/alamat', [PortalWorkLocationController::class, 'reverseGeocode'])->middleware('throttle:30,1')->name('portal.settings.work-location.reverse');
    });
Route::post('/portal/logout', [PortalController::class, 'logout'])
    ->middleware('auth')
    ->name('portal.logout');

Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'show'])
    ->middleware(['signed', 'throttle:email-verification-link'])
    ->name('verification.notice');

Route::post('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'confirm'])
    ->middleware(['signed', 'throttle:email-verification-link'])
    ->name('verification.confirmation');
