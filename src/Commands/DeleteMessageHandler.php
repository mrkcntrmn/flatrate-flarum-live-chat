<?php
/*
 * This file is part of flatrate/flarum-live-chat
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlatRate\LiveChat\Commands;

use Illuminate\Contracts\Events\Dispatcher;
use FlatRate\LiveChat\Auth\ChatAuthorization;
use FlatRate\LiveChat\ChatRepository;
use FlatRate\LiveChat\Event\Message\Deleting;
use FlatRate\LiveChat\MessageRepository;
use Flarum\User\Exception\PermissionDeniedException;

class DeleteMessageHandler
{
    public function __construct(
        private MessageRepository $messages,
        private ChatRepository $chats,
        private Dispatcher $events,
        private ChatAuthorization $auth
    ) {
    }

    public function handle(DeleteMessage $command)
    {
        $actor = $command->actor;
        $this->auth->assertNotGuest($actor);
        $this->auth->assertNotSuspended($actor);
        $this->auth->assertEnabled($actor);

        $message = $this->messages->findOrFail($command->id);

        $actor->assertPermission(!$message->type);

        $chat = $this->chats->findOrFail($message->chat_id, $actor);
        $this->auth->assertCanReadRoom($actor, $chat);

        $chatUser = $chat->getChatUser($actor);
        $isGlobalModerator = $actor->isAdmin() || $actor->can(ChatAuthorization::PERM_MODERATE);
        $isOwner = (int) $message->user_id === (int) $actor->id;

        if (!$isOwner) {
            $this->auth->assertCanModerate($actor);
        } else {
            if ($chatUser && $chatUser->removed_at && !$isGlobalModerator) {
                throw new PermissionDeniedException();
            }
            $actor->assertCan('flatrate-live-chat.permissions.delete');
        }

        $this->events->dispatch(new Deleting($message, $actor));

        $message->deleted_by = $actor->id;
        $message->save();
        $message->delete();

        return $message;
    }
}
