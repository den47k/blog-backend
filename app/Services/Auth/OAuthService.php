<?php

namespace App\Services\Auth;

use App\Enums\AuthStatus;
use App\Enums\OtpPurpose;
use App\Enums\TokenAbility;
use App\Enums\UserStatus;
use App\Events\Auth\AuthAudited;
use App\Models\OAuthIdentity;
use App\Models\User;
use App\Notifications\EmailOtpNotification;
use App\Repositories\Eloquent\OAuthIdentityRepository;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class OAuthService
{
    public const ALLOWED_PROVIDERS = ['google', 'github'];

    public const STATE_TTL_SECONDS = 600;

    public const LINK_TTL_MINUTES = 10;

    public const REGISTER_TTL_MINUTES = 30;

    public function __construct(
        private readonly OAuthIdentityRepository $identityRepository,
        private readonly UserRepository $userRepository,
        private readonly OtpService $otpService,
        private readonly TokenService $tokenService,
        private readonly DeviceService $deviceService,
    ) {}

    public function redirectUrl(string $provider): array
    {
        return $this->buildRedirect($provider, []);
    }

    public function linkRedirectUrl(User $user, string $provider): array
    {
        return $this->buildRedirect($provider, ['intent' => 'link', 'user_id' => $user->id]);
    }

    public function handleCallback(string $provider, string $deviceName, Request $request): AuthResult
    {
        $cached = $this->pullState($provider, $request);
        if (isset($cached['intent'])) {
            throw new BadRequestHttpException('Invalid or expired OAuth state.');
        }

        $socialUser = Socialite::driver($provider)->stateless()->user();
        $providerUid = (string) $socialUser->getId();
        $providerEmail = $socialUser->getEmail();
        $pVerified = $this->extractEmailVerified($provider, $socialUser);

        $identity = $this->identityRepository->findByProviderUid($provider, $providerUid);
        if ($identity) {
            return $this->outcomeFor($identity->user, $deviceName, $request);
        }

        $localUser = $providerEmail
            ? $this->userRepository->findByEmail($providerEmail)
            : null;

        if ($localUser) {
            if ($localUser->email_verified_at && $pVerified) {
                $this->createIdentity($localUser, $provider, $providerUid, $providerEmail, $pVerified, $socialUser);

                return $this->outcomeFor($localUser, $deviceName, $request);
            }

            Cache::put(
                "oauth:link:{$localUser->id}:{$provider}",
                [
                    'provider' => $provider,
                    'provider_user_id' => $providerUid,
                    'provider_email' => $providerEmail,
                    'provider_email_verified' => $pVerified,
                    'data' => (array) ($socialUser->user ?? []),
                ],
                self::STATE_TTL_SECONDS,
            );

            $linkToken = $this->tokenService->issueToken(
                $localUser,
                "oauth-link:{$provider}",
                [TokenAbility::OAuthLinkPending->value],
                Carbon::now()->addMinutes(self::LINK_TTL_MINUTES),
            );

            return new AuthResult(
                AuthStatus::LinkRequired,
                $linkToken,
                expiresIn: self::LINK_TTL_MINUTES * 60,
            );
        }

        $newUser = $this->createPendingUser(
            $pVerified ? UserStatus::PendingProfile : UserStatus::PendingEmail,
            $provider,
            $providerUid,
            $providerEmail,
            $socialUser,
        );

        return $this->outcomeFor($newUser, $deviceName, $request);
    }

    public function linkToUser(User $user, string $provider, Request $request): void
    {
        $cached = $this->pullState($provider, $request);
        if (($cached['intent'] ?? null) !== 'link' || ($cached['user_id'] ?? null) !== $user->id) {
            throw new BadRequestHttpException('Invalid or expired OAuth state.');
        }

        $socialUser = Socialite::driver($provider)->stateless()->user();
        $providerUid = (string) $socialUser->getId();

        $existing = $this->identityRepository->findByProviderUid($provider, $providerUid);
        if ($existing) {
            throw ValidationException::withMessages([
                'identity' => [$existing->user_id === $user->id
                    ? 'This account is already connected.'
                    : 'This account is already connected to another Wisp account.'],
            ]);
        }

        if ($this->identityRepository->findForUserByProvider($user, $provider)) {
            throw ValidationException::withMessages([
                'identity' => ['Another account from this provider is already connected. Unlink it first.'],
            ]);
        }

        $this->createIdentity(
            $user,
            $provider,
            $providerUid,
            $socialUser->getEmail(),
            $this->extractEmailVerified($provider, $socialUser),
            $socialUser,
        );
    }

    public function confirmLink(User $user, string $provider, string $password, string $deviceName, Request $request): AuthResult
    {
        $this->assertProvider($provider);

        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['Invalid password.'],
            ]);
        }

        $cached = Cache::pull("oauth:link:{$user->id}:{$provider}");
        if (! $cached || $cached['provider'] !== $provider) {
            throw ValidationException::withMessages([
                'oauth' => ['No pending link request for this provider.'],
            ]);
        }

        $user = DB::transaction(function () use ($user, $cached) {
            $this->identityRepository->create([
                'user_id' => $user->id,
                'provider' => $cached['provider'],
                'provider_user_id' => $cached['provider_user_id'],
                'provider_email' => $cached['provider_email'],
                'provider_email_verified' => $cached['provider_email_verified'],
                'data' => $cached['data'],
                'linked_at' => now(),
            ]);

            if ($cached['provider_email_verified'] && ! $user->email_verified_at) {
                $user = $this->userRepository->markEmailVerified($user);
            }

            if ($user->email_verified_at && $user->status === UserStatus::PendingEmail) {
                $user = $this->userRepository->update($user, ['status' => UserStatus::PendingProfile]);
            }

            return $user;
        });

        $this->tokenService->revokeCurrent($user);

        event(new AuthAudited('oauth.identity.linked', $user, [
            'provider' => $cached['provider'],
            'provider_user_id' => $cached['provider_user_id'],
            'provider_email' => $cached['provider_email'],
        ]));

        return $this->outcomeFor($user, $deviceName, $request);
    }

    public function identities(User $user): Collection
    {
        $identities = $this->identityRepository->allForUser($user);
        $canUnlink = $this->canUnlink($user, $identities->count());

        return $identities->each->setAttribute('can_unlink', $canUnlink);
    }

    public function unlink(User $user, string $identityId): void
    {
        $identity = $this->identityRepository->findForUser($user, $identityId);

        if (! $identity) {
            throw (new ModelNotFoundException)->setModel(OAuthIdentity::class, [$identityId]);
        }

        $remaining = $this->identityRepository->countOthersForUser($user, $identityId);

        if (! $this->canUnlink($user, $remaining + 1)) {
            throw ValidationException::withMessages([
                'identity' => ['Cannot unlink last auth method without setting a password first.'],
            ]);
        }

        $provider = $identity->provider;
        $providerUid = $identity->provider_user_id;

        $this->identityRepository->delete($identity);

        event(new AuthAudited('oauth.identity.unlinked', $user, [
            'provider' => $provider,
            'provider_user_id' => $providerUid,
        ]));
    }

    private function buildRedirect(string $provider, array $state): array
    {
        $this->assertProvider($provider);

        $nonce = Str::random(40);
        Cache::put("oauth:state:{$nonce}", [
            'provider' => $provider,
            'issued_at' => time(),
            ...$state,
        ], self::STATE_TTL_SECONDS);

        $driver = Socialite::driver($provider)->stateless();
        if ($provider === 'github') {
            $driver = $driver->scopes(['user:email']);
        }

        $url = $driver->with(['state' => $nonce])->redirect()->getTargetUrl();

        return ['url' => $url];
    }

    private function pullState(string $provider, Request $request): array
    {
        $this->assertProvider($provider);

        $state = $request->input('state');
        if (! $state) {
            throw new BadRequestHttpException('Missing OAuth state.');
        }

        $cached = Cache::pull("oauth:state:{$state}");
        if (! $cached || $cached['provider'] !== $provider) {
            throw new BadRequestHttpException('Invalid or expired OAuth state.');
        }

        if ($cached['issued_at'] < time() - self::STATE_TTL_SECONDS) {
            throw new BadRequestHttpException('OAuth state expired.');
        }

        return $cached;
    }

    private function canUnlink(User $user, int $identityCount): bool
    {
        return $identityCount > 1 || $user->password_changed_at !== null;
    }

    private function outcomeFor(User $user, string $deviceName, Request $request): AuthResult
    {
        if ($user->status === UserStatus::Active) {
            return $this->deviceService->issueOrChallenge($user, $deviceName, $request);
        }

        if ($user->status === UserStatus::PendingEmail) {
            $code = $this->otpService->issue($user->email, OtpPurpose::Register, $request->ip());
            $user->notify(new EmailOtpNotification($code, OtpPurpose::Register->value));
        }

        return new AuthResult(
            AuthStatus::from($user->status->value),
            $this->tokenService->issueToken(
                $user,
                'registration',
                [TokenAbility::RegisterPending->value],
                Carbon::now()->addMinutes(self::REGISTER_TTL_MINUTES),
            ),
            $user,
            expiresIn: self::REGISTER_TTL_MINUTES * 60,
        );
    }

    private function createPendingUser(
        UserStatus $status,
        string $provider,
        string $providerUid,
        ?string $providerEmail,
        SocialiteUser $socialUser,
    ): User {
        $verified = $status === UserStatus::PendingProfile;

        return DB::transaction(function () use ($status, $verified, $provider, $providerUid, $providerEmail, $socialUser) {
            $user = $this->userRepository->create([
                'email' => $providerEmail,
                'email_verified_at' => $verified ? now() : null,
                'name' => $socialUser->getName() ?: null,
                'tag' => null,
                'password' => Hash::make(Str::random(64)),
                'status' => $status,
            ]);
            $this->createIdentity($user, $provider, $providerUid, $providerEmail, $verified, $socialUser);

            return $user;
        });
    }

    private function createIdentity(
        User $user,
        string $provider,
        string $providerUid,
        ?string $providerEmail,
        bool $pVerified,
        SocialiteUser $socialUser,
    ): void {
        $this->identityRepository->create([
            'user_id' => $user->id,
            'provider' => $provider,
            'provider_user_id' => $providerUid,
            'provider_email' => $providerEmail,
            'provider_email_verified' => $pVerified,
            'data' => (array) ($socialUser->user ?? []),
            'linked_at' => now(),
        ]);

        event(new AuthAudited('oauth.identity.linked', $user, [
            'provider' => $provider,
            'provider_user_id' => $providerUid,
            'provider_email' => $providerEmail,
        ]));
    }

    private function extractEmailVerified(string $provider, SocialiteUser $socialUser): bool
    {
        $raw = $socialUser->user ?? [];

        return match ($provider) {
            'google' => (bool) ($raw['email_verified'] ?? $raw['verified_email'] ?? false),
            'github' => true,
            default => false,
        };
    }

    private function assertProvider(string $provider): void
    {
        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            throw new BadRequestHttpException("Unsupported OAuth provider: {$provider}");
        }
    }
}
