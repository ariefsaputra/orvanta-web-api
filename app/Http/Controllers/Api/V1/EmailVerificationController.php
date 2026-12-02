<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResendVerificationRequest;
use App\Models\User;
use App\Services\Authentication\EmailVerificationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmailVerificationController extends Controller
{
    public function resend(
        ResendVerificationRequest $request,
        EmailVerificationService $verification,
    ): JsonResponse {
        $verification->requestResend(
            $request->validated('email'),
            $request->idempotencyKey(),
        );

        return response()->json([
            'message' => 'If registration can be completed for this email, verification instructions will be sent.',
        ], Response::HTTP_ACCEPTED);
    }

    public function show(): View
    {
        return view('auth.email-verification');
    }

    public function confirm(Request $request, EmailVerificationService $verification): View
    {
        $userId = (string) $request->route('id');

        if (! $verification->verify($userId, (string) $request->route('hash'))) {
            abort_if(
                User::query()->whereKey($userId)->whereNotNull('email_verified_at')->exists(),
                Response::HTTP_CONFLICT,
            );
            abort(Response::HTTP_FORBIDDEN);
        }

        return view('auth.email-verification-success');
    }
}
