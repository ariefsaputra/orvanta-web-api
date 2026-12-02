<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PayrollWorkdayVersionRequest;
use App\Http\Resources\Api\V1\PayrollWorkdayVersionResource;
use App\Models\User;
use App\Services\Payroll\PayrollWorkdayVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollWorkdayVersionController extends Controller
{
    public function __construct(private readonly PayrollWorkdayVersionService $service) {}

    public function index(Request $request, string $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return PayrollWorkdayVersionResource::collection($this->service->history(
            $actor, $schedule, (int) $request->query('per_page', 15),
        ))->response();
    }

    public function store(PayrollWorkdayVersionRequest $request, string $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new PayrollWorkdayVersionResource($this->service->create($actor, $schedule, $request->validated())))
            ->response()->setStatusCode(201);
    }
}
