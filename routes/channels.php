<?php

use App\Models\User;
use App\Repositories\Eloquent\ParticipantRepository;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;

Broadcast::channel(
    'user.{userId}',
    fn (User $user, string $userId) => $user->id === $userId,
);

Broadcast::channel(
    'typing.{conversationId}',
    fn (User $user, string $conversationId) => Str::isUuid($conversationId)
        && app(ParticipantRepository::class)->isJoined($conversationId, $user->id),
);
