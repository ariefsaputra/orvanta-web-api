<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeSalaryRequest;
use App\Http\Resources\Api\V1\EmployeeSalaryResource;
use App\Models\User;
use App\Services\Payroll\EmployeeSalaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeSalaryController extends Controller
{
    public function __construct(private readonly EmployeeSalaryService $service) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return EmployeeSalaryResource::collection($this->service->history(
            $actor, $employee, (int) $request->query('per_page', 15),
        ))->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(EmployeeSalaryRequest $request, string $employee): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new EmployeeSalaryResource($this->service->create($actor, $employee, $request->validated())))
            ->response()->setStatusCode(201)->header('Cache-Control', 'private, no-store');
    }
}
