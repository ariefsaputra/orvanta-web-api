<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeDocumentRequest;
use App\Http\Resources\Api\V1\EmployeeDocumentResource;
use App\Services\HrCore\EmployeeDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    public function __construct(private readonly EmployeeDocumentService $service) {}

    public function index(string $employee): JsonResponse
    {
        return EmployeeDocumentResource::collection($this->service->documents($employee))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(EmployeeDocumentRequest $request, string $employee): JsonResponse
    {
        return (new EmployeeDocumentResource($this->service->upload(
            $employee,
            $request->validated(),
            $request->file('file'),
            (string) $request->user()->getAuthIdentifier(),
        )))->response($request)->setStatusCode(201);
    }

    public function show(string $employee, string $document): EmployeeDocumentResource
    {
        return new EmployeeDocumentResource($this->service->document($employee, $document));
    }

    public function download(string $employee, string $document): StreamedResponse
    {
        return $this->service->download($employee, $document);
    }

    public function archive(string $employee, string $document): Response
    {
        $this->service->archive($employee, $document);

        return response()->noContent();
    }
}
