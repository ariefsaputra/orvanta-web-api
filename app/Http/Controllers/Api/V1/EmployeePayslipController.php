<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PayslipResource;
use App\Models\User;
use App\Services\Payroll\PayslipPdfService;
use App\Services\Payroll\PayslipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmployeePayslipController extends Controller
{
    public function __construct(private readonly PayslipService $service, private readonly PayslipPdfService $pdf) {}

    public function index(Request $request): JsonResponse
    {
        return PayslipResource::collection($this->service->employeeList($this->actor($request), (int) $request->query('per_page', 15)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $payslip): JsonResponse
    {
        return (new PayslipResource($this->service->employeeShow($this->actor($request), $payslip)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $payslip): Response
    {
        $actor = $this->actor($request);

        return $this->pdf->download($actor, $this->service->employeeShow($actor, $payslip));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
