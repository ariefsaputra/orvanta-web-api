<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PayslipDraftRequest;
use App\Http\Requests\Api\V1\PublishPayslipRequest;
use App\Http\Resources\Api\V1\PayslipResource;
use App\Models\User;
use App\Services\Payroll\PayslipPdfService;
use App\Services\Payroll\PayslipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PayslipController extends Controller
{
    public function __construct(private readonly PayslipService $service, private readonly PayslipPdfService $pdf) {}

    public function index(Request $request): JsonResponse
    {
        return PayslipResource::collection($this->service->ownerList($this->actor($request), (int) $request->query('per_page', 15)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(PayslipDraftRequest $request): JsonResponse
    {
        return (new PayslipResource($this->service->create($this->actor($request), $request->validated())))
            ->response()->setStatusCode(201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $payslip): JsonResponse
    {
        return (new PayslipResource($this->service->ownerShow($this->actor($request), $payslip)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function update(PayslipDraftRequest $request, string $payslip): JsonResponse
    {
        return (new PayslipResource($this->service->update($this->actor($request), $payslip, $request->validated())))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function publish(PublishPayslipRequest $request, string $payslip): JsonResponse
    {
        return (new PayslipResource($this->service->publish($this->actor($request), $payslip, (int) $request->validated('expected_version'))))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $payslip): Response
    {
        $actor = $this->actor($request);

        return $this->pdf->download($actor, $this->service->ownerShow($actor, $payslip));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
