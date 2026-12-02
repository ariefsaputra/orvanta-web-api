<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OperationalNotificationListRequest;
use App\Http\Resources\Api\V1\NotificationDeliveryIssueResource;
use App\Http\Resources\Api\V1\OperationalNotificationResource;
use App\Models\User;
use App\Services\OperationalNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationalNotificationController extends Controller
{
    public function index(OperationalNotificationListRequest $request, OperationalNotificationService $service): JsonResponse
    {
        return OperationalNotificationResource::collection($service->inbox($this->user($request), (int) $request->validated('per_page', 20)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function markRead(Request $request, string $notification, OperationalNotificationService $service): JsonResponse
    {
        return (new OperationalNotificationResource($service->markRead($this->user($request), $notification)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function deliveryIssues(OperationalNotificationListRequest $request, OperationalNotificationService $service): JsonResponse
    {
        return NotificationDeliveryIssueResource::collection(
            $service->deliveryIssues($this->user($request), (int) $request->validated('per_page', 20)),
        )->response()->header('Cache-Control', 'private, no-store');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
