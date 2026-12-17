<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SetPasswordRequest;
use App\Services\Auth\PasswordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PasswordController extends Controller
{
    public function __construct(
        private readonly PasswordService $passwordService,
    ) {}

    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $this->passwordService->sendResetLink($request->validated('email'));

        return response()->json([
            'message' => 'A reset link will be sent if account exists.',
        ]);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        return response()->json([
            'message' => $this->passwordService->reset(
                $request->validated('email'),
                $request->validated('token'),
                $request->validated('password'),
            ),
        ]);
    }

    public function change(ChangePasswordRequest $request): Response
    {
        $this->passwordService->change(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
        );

        return response()->noContent();
    }

    public function sendSetCode(Request $request): Response
    {
        $this->passwordService->sendSetCode($request->user(), $request->ip());

        return response()->noContent();
    }

    public function set(SetPasswordRequest $request): Response
    {
        $this->passwordService->set(
            $request->user(),
            $request->validated('otp'),
            $request->validated('password'),
        );

        return response()->noContent();
    }
}
