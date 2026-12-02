<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CsvEmployeeImportRequest;
use App\Services\HrCore\EmployeeImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class EmployeeImportController extends Controller
{
    public function __construct(private readonly EmployeeImportService $service) {}

    public function template(): Response
    {
        return response($this->service->template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="employee-import-template.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function import(CsvEmployeeImportRequest $request): JsonResponse
    {
        $result = $this->service->import(
            $request->file('file'),
            (string) $request->user()->getAuthIdentifier(),
        );

        if ($result['errors'] !== []) {
            return response()->json([
                'message' => 'The import contains invalid rows.',
                'errors' => ['rows' => $result['errors']],
                'summary' => $result['summary'],
            ], 422);
        }

        return response()->json([
            'message' => 'Employees imported successfully.',
            'summary' => $result['summary'],
        ], 201);
    }
}
