<?php

namespace App\Http\Resources\User;

use Illuminate\Http\Request;

class AuthenticatedUserResource extends UserResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'email' => $this->email,
            'isEmailVerified' => (bool) $this->email_verified_at,
            'twoFactorEnabled' => $this->hasTwoFactorEnabled(),
            'hasPassword' => $this->password_changed_at !== null,
        ];
    }
}
