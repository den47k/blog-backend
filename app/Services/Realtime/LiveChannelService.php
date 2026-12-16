<?php

namespace App\Services\Realtime;

use App\Models\User;
use App\Repositories\Eloquent\ParticipantRepository;

class LiveChannelService
{
    public function __construct(
        private readonly CentrifugoClient $client,
        private readonly ParticipantRepository $participantRepository,
    ) {}

    public function channel(string $conversationId): string
    {
        return "live:{$conversationId}";
    }

    public function channelsFor(User $user): array
    {
        return array_map(
            fn (string $id) => $this->channel($id),
            $this->participantRepository->joinedConversationIds($user),
        );
    }

    public function subscribe(string $conversationId, iterable $userIds): void
    {
        foreach ($userIds as $userId) {
            $this->client->subscribe($userId, $this->channel($conversationId));
        }
    }

    public function unsubscribe(string $conversationId, iterable $userIds): void
    {
        foreach ($userIds as $userId) {
            $this->client->unsubscribe($userId, $this->channel($conversationId));
        }
    }
}
