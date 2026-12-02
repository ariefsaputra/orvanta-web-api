<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmploymentContractRequest;
use App\Http\Resources\Api\V1\EmploymentContractResource;
use App\Services\HrCore\EmploymentContractService;
use Illuminate\Http\JsonResponse;

class EmploymentContractController extends Controller
{
    public function __construct(private readonly EmploymentContractService $service) {}

    public function index(string $employee): JsonResponse
    {
        return EmploymentContractResource::collection($this->service->contracts($employee))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(EmploymentContractRequest $request, string $employee): JsonResponse
    {
        return (new EmploymentContractResource($this->service->create(
            $employee,
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        )))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $employee, string $contract): EmploymentContractResource
    {
        return new EmploymentContractResource($this->service->contract($employee, $contract));
    }

    public function update(EmploymentContractRequest $request, string $employee, string $contract): EmploymentContractResource
    {
        return new EmploymentContractResource($this->service->update(
            $employee,
            $contract,
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        ));
    }
}
