<?php

namespace App\Services\Auth;

use App\Enums\OtpPurpose;
use App\Events\Auth\AuthAudited;
use App\Models\User;
use App\Notifications\EmailOtpNotification;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class PasswordService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly OtpService $otpService,
        private readonly TokenService $tokenService,
    ) {}

    public function verifyCredentials(string $email, string $password): User
    {
        $user = $this->userRepository->findByEmail($email);

        if (! $user || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => [trans('auth.failed')],
            ]);
        }

        return $user;
    }

    public function sendResetLink(string $email): void
    {
        Password::sendResetLink(['email' => $email]);
    }

    public function reset(string $email, string $token, string $newPassword): string
    {
        $status = Password::reset(
            ['email' => $email, 'token' => $token, 'password' => $newPassword],
            fn (User $user) => $this->store($user, $newPassword, null, 'password.reset'),
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return __($status);
    }

    public function change(User $user, string $currentPassword, string $newPassword): void
    {
        if (! $this->hasPassword($user)) {
            throw ValidationException::withMessages([
                'password' => ['This account has no password yet. Set one first.'],
            ]);
        }

        if (! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $this->store($user, $newPassword, $user->currentAccessToken()?->id, 'password.changed');
    }

    public function sendSetCode(User $user, ?string $ip = null): void
    {
        $this->assertNoPassword($user);

        $code = $this->otpService->issue($user->email, OtpPurpose::SetPassword, $ip);
        $user->notify(new EmailOtpNotification($code, OtpPurpose::SetPassword->value));
    }

    public function set(User $user, string $otp, string $newPassword): void
    {
        $this->assertNoPassword($user);

        $this->otpService->verify($user->email, OtpPurpose::SetPassword, $otp);

        $this->store($user, $newPassword, $user->currentAccessToken()?->id, 'password.set');
    }

    private function store(User $user, string $newPassword, ?int $keepTokenId, string $auditEvent): void
    {
        $this->userRepository->update($user, ['password' => $newPassword]);
        $this->userRepository->markPasswordChanged($user);
        $this->tokenService->revokeAllExcept($user, $keepTokenId);

        event(new AuthAudited($auditEvent, $user));
    }

    private function assertNoPassword(User $user): void
    {
        if ($this->hasPassword($user)) {
            throw ValidationException::withMessages([
                'password' => ['This account already has a password.'],
            ]);
        }
    }

    private function hasPassword(User $user): bool
    {
        return $user->password_changed_at !== null;
    }
}
