<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeePhotoRequest;
use App\Http\Requests\Api\V1\EmployeeRequest;
use App\Http\Requests\Api\V1\EmployeeStatusRequest;
use App\Http\Resources\Api\V1\EmployeeResource;
use App\Services\HrCore\EmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $service) {}

    public function index(Request $request): JsonResponse
    {
        return EmployeeResource::collection($this->service->employees($request->query()))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(EmployeeRequest $request): JsonResponse
    {
        return (new EmployeeResource($this->service->create(
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        )))->response($request)->setStatusCode(201);
    }

    public function show(string $employee): JsonResponse
    {
        return (new EmployeeResource($this->service->employee($employee)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function update(EmployeeRequest $request, string $employee): EmployeeResource
    {
        return new EmployeeResource($this->service->update(
            $employee,
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        ));
    }

    public function updateStatus(EmployeeStatusRequest $request, string $employee): EmployeeResource
    {
        return new EmployeeResource($this->service->changeStatus(
            $employee,
            $request->validated('status'),
            (string) $request->user()->getAuthIdentifier(),
        ));
    }

    public function destroy(Request $request, string $employee): Response
    {
        $this->service->archive($employee, (string) $request->user()->getAuthIdentifier());

        return response()->noContent();
    }

    public function storePhoto(EmployeePhotoRequest $request, string $employee): EmployeeResource
    {
        return new EmployeeResource($this->service->storePhoto($employee, $request->file('file')));
    }

    public function downloadPhoto(string $employee)
    {
        $path = $this->service->photoPath($employee);

        return Storage::disk('hr-private')->download(
            $path,
            'employee-photo',
            [
                'Content-Type' => Storage::disk('hr-private')->mimeType($path),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }

    public function deletePhoto(string $employee): Response
    {
        $this->service->deletePhoto($employee);

        return response()->noContent();
    }
}
