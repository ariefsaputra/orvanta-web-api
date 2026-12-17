<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ReportSummaryRequest;
use App\Models\User;
use App\Services\ReportSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ReportSummaryController extends Controller
{
    public function dashboard(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        return $this->response($reports->dashboard($this->user($request)));
    }

    public function activeEmployees(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        return $this->response($reports->activeEmployees($this->user($request)));
    }

    public function daily(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        $date = $request->validated('date');

        return $this->response($reports->attendance($this->user($request), $date, $date));
    }

    public function monthly(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        $month = Carbon::createFromFormat('!Y-m', $request->validated('month'), 'UTC');

        return $this->response($reports->attendance($this->user($request), $month->toDateString(), $month->copy()->endOfMonth()->toDateString()));
    }

    public function leave(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        return $this->response($reports->leave($this->user($request), $request->validated('from'), $request->validated('to')));
    }

    public function payslips(ReportSummaryRequest $request, ReportSummaryService $reports): JsonResponse
    {
        return $this->response($reports->payslips($this->user($request), $request->validated('month')));
    }

    private function user(ReportSummaryRequest $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function response(array $data): JsonResponse
    {
        return (new JsonResource($data))->response()->header('Cache-Control', 'private, no-store');
    }
}
