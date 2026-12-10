<?php

namespace App\Events\User;

use App\Http\Resources\User\UserResource;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $user,
        public array $recipientIds,
    ) {}

    public function broadcastAs(): string
    {
        return 'user.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'user' => (new UserResource($this->user))->resolve(),
        ];
    }

    public function broadcastOn(): array
    {
        return array_map(
            fn (string $id) => new PrivateChannel("user.{$id}"),
            $this->recipientIds,
        );
    }
}
