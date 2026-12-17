<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\OAuthConfirmLinkRequest;
use App\Http\Resources\Auth\OAuthIdentityResource;
use App\Http\Responses\AuthResponse;
use App\Services\Auth\OAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class OAuthController extends Controller
{
    public function __construct(
        private readonly OAuthService $oauthService,
    ) {}

    public function redirect(Request $request, string $provider): JsonResponse
    {
        return response()->json($this->oauthService->redirectUrl($provider));
    }

    public function callback(Request $request, string $provider): JsonResponse
    {
        return AuthResponse::from($this->oauthService->handleCallback(
            $provider,
            $request->query('device_name', $provider),
            $request,
        ));
    }

    public function linkRedirect(Request $request, string $provider): JsonResponse
    {
        return response()->json($this->oauthService->linkRedirectUrl($request->user(), $provider));
    }

    public function linkCallback(Request $request, string $provider): Response
    {
        $this->oauthService->linkToUser($request->user(), $provider, $request);

        return response()->noContent();
    }

    public function confirmLink(OAuthConfirmLinkRequest $request, string $provider): JsonResponse
    {
        return AuthResponse::from($this->oauthService->confirmLink(
            $request->user(),
            $provider,
            $request->validated('password'),
            $request->validated('device_name'),
            $request,
        ));
    }

    public function identities(Request $request): AnonymousResourceCollection
    {
        return OAuthIdentityResource::collection(
            $this->oauthService->identities($request->user()),
        );
    }

    public function unlink(Request $request, string $id): Response
    {
        $this->oauthService->unlink($request->user(), $id);

        return response()->noContent();
    }
}
