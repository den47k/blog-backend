<?php

namespace App\Repositories\Eloquent;

use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class OAuthIdentityRepository
{
    public function findByProviderUid(string $provider, string $providerUid): ?OAuthIdentity
    {
        return OAuthIdentity::where('provider', $provider)
            ->where('provider_user_id', $providerUid)
            ->first();
    }

    public function allForUser(User $user): Collection
    {
        return OAuthIdentity::where('user_id', $user->id)
            ->orderBy('provider')
            ->get();
    }

    public function findForUserByProvider(User $user, string $provider): ?OAuthIdentity
    {
        return OAuthIdentity::where('user_id', $user->id)
            ->where('provider', $provider)
            ->first();
    }

    public function findForUser(User $user, string $id): ?OAuthIdentity
    {
        return OAuthIdentity::where('user_id', $user->id)
            ->where('id', $id)
            ->first();
    }

    public function countOthersForUser(User $user, string $exceptId): int
    {
        return OAuthIdentity::where('user_id', $user->id)
            ->where('id', '!=', $exceptId)
            ->count();
    }

    public function create(array $data): OAuthIdentity
    {
        return OAuthIdentity::create($data);
    }

    public function delete(OAuthIdentity $identity): void
    {
        $identity->delete();
    }
}
