<?php

namespace App\Http\Resources\Auth;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OAuthIdentityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'email' => $this->provider_email,
            'linkedAt' => ($this->linked_at ?? $this->created_at)->toISOString(),
            'canUnlink' => (bool) $this->can_unlink,
        ];
    }
}
