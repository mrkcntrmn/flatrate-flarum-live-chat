<?php
/*
 * This file is part of flatrate/flarum-live-chat
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlatRate\LiveChat\Commands;

use Carbon\Carbon;
use FlatRate\LiveChat\Auth\ChatAuthorization;
use FlatRate\LiveChat\ChatRepository;
use FlatRate\LiveChat\MessageRepository;
use FlatRate\LiveChat\MessageValidator;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use FlatRate\LiveChat\Event\Message\Saved;

class EditMessageHandler
{
    /**
     * @var MessageRepository
     */
    protected $messages;

    /**
     * @var MessageValidator
     */
    protected $validator;

    /**
     * @var ChatRepository
     */
    protected $chats;

    /**
     * @var Dispatcher
     */
    protected $events;

    /**
     * @var ChatAuthorization
     */
    protected $auth;

    /**
     * @param MessageRepository             $messages
     * @param MessageValidator              $validator
     * @param ChatRepository                $chats
     * @param Dispatcher                    $events
     * @param ChatAuthorization|null        $auth
     */
    public function __construct(
        MessageRepository $messages,
        MessageValidator $validator,
        ChatRepository $chats,
        Dispatcher $events,
        ?ChatAuthorization $auth = null
    ) {
        $this->messages  = $messages;
        $this->validator = $validator;
        $this->chats = $chats;
        $this->events = $events;
        $this->auth = $auth ?? new ChatAuthorization();
    }

    /**
     * Handles the command execution.
     *
     * @param EditMessage $command
     * @return \FlatRate\LiveChat\Message
     */
    public function handle(EditMessage $command)
    {
        $message_id = $command->id;
        $actor = $command->actor;
        $data = $command->data;
        $attributes = Arr::get($data, 'attributes', []);
        $actions = is_array($attributes) ? ($attributes['actions'] ?? null) : null;

        if (!is_array($actions) || (!array_key_exists('msg', $actions) && !array_key_exists('hide', $actions))) {
            throw new PermissionDeniedException();
        }

        $this->auth->assertNotGuest($actor);
        $this->auth->assertNotSuspended($actor);
        $this->auth->assertEnabled($actor);

        $message = $this->messages->findOrFail($message_id);

        $actor->assertPermission(
            !$message->type
        );

        $chat = $this->chats->findOrFail($message->chat_id, $actor);
        $this->auth->assertCanReadRoom($actor, $chat);

        $chatUser = $chat->getChatUser($actor);
        $canModerate = ($chatUser && !$chatUser->removed_at && $chatUser->role != 0)
            || $actor->isAdmin()
            || $actor->can(ChatAuthorization::PERM_MODERATE);

        if ($chatUser && $chatUser->removed_at && !$canModerate) {
            throw new PermissionDeniedException();
        }

        if (isset($actions['msg'])) {
            $actor->assertCan('flatrate-live-chat.permissions.edit');
            $actor->assertPermission((int) $actor->id === (int) $message->user_id);
            $actor->assertPermission($message->message != $actions['msg']);

            $message->message = $actions['msg'];
            $message->edited_at = Carbon::now();

            $this->validator->assertValid($message->getDirty());

            $message->save();
        } elseif (isset($actions['hide'])) {
            $actor->assertCan('flatrate-live-chat.permissions.delete');

            if ($actions['hide']) {
                if ((int) $message->user_id !== (int) $actor->id) {
                    $actor->assertPermission($canModerate);
                }
                $message->deleted_by = $actor->id;
            } else {
                if ((int) $message->deleted_by !== (int) $actor->id) {
                    $actor->assertPermission($canModerate);
                }
                $message->deleted_by = null;
            }

            $message->save();
            $actions['invoker'] = $actor->id;
        } else {
            throw new PermissionDeniedException();
        }
        $message->actions = $actions;

        $this->events->dispatch(
            new Saved($message, $actor, $data, false)
        );

        return $message;
    }
}
