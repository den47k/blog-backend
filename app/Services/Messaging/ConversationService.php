<?php

namespace App\Services\Messaging;

use App\Events\Conversation\ConversationDeleted;
use App\Models\Conversation;
use App\Models\User;
use App\Repositories\Eloquent\ConversationRepository;
use App\Repositories\Eloquent\ParticipantRepository;
use App\Repositories\Eloquent\UserRepository;
use App\Services\Realtime\LiveChannelService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class ConversationService
{
    public function __construct(
        private readonly ConversationRepository $conversationRepository,
        private readonly UserRepository $userRepository,
        private readonly ParticipantRepository $participantRepository,
        private readonly AttachmentService $attachmentService,
        private readonly LiveChannelService $liveChannels,
    ) {}

    public function getConversationsForUser(User $user, int $perPage = 20): CursorPaginator
    {
        return $this->conversationRepository->getForUser($user, $perPage);
    }

    public function getPrivateConversation(User $user, string $tag): Conversation
    {
        $targetUser = $this->userRepository->findByTag($tag);
        $conversation = $this->conversationRepository->findExistingPrivate($user, $targetUser);

        if (! $conversation || ! $this->participantRepository->find($conversation, $user->id)?->joined_at) {
            throw new ModelNotFoundException('Conversation not found');
        }

        return $conversation;
    }

    public function createPrivateConversation(User $initiator, string $recipientId, bool $joinNow): Conversation
    {
        $other = $this->userRepository->findOrFail($recipientId);

        return DB::transaction(function () use ($initiator, $other, $joinNow) {
            $existingConversation = $this->conversationRepository->findExistingPrivate($initiator, $other);

            if ($existingConversation) {
                if ($joinNow) {
                    $participant = $this->participantRepository->find($existingConversation, $initiator->id);

                    if ($participant && ! $participant->joined_at) {
                        $this->participantRepository->markJoined($participant);
                    }
                }

                return $existingConversation;
            }

            $conversation = $this->conversationRepository->create([
                'conversation_type' => 'private',
            ]);

            $this->participantRepository->add($conversation, $initiator, $joinNow ? now() : null);
            $this->participantRepository->add($conversation, $other, null);

            return $conversation;
        });
    }

    public function deleteConversation(Conversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            $recipients = $this->participantRepository->getUsers($conversation);

            $conversationId = $conversation->id;
            $this->conversationRepository->delete($conversation);

            broadcast(new ConversationDeleted($conversationId, $recipients->all()));

            $recipientIds = $recipients->pluck('id')->all();
            DB::afterCommit(fn () => $this->liveChannels->unsubscribe($conversationId, $recipientIds));
        });

        $this->attachmentService->deleteForConversation($conversation->id);
    }

    public function markConversationAsRead(Conversation $conversation, User $user): void
    {
        $this->participantRepository->markRead($conversation, $user->id);
    }
}
