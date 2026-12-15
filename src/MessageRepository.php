<?php
/*
 * This file is part of flatrate/flarum-live-chat
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlatRate\LiveChat;

use Carbon\Carbon;
use Flarum\User\User;
use Flarum\Database\AbstractModel;
use Illuminate\Database\Eloquent\Builder;
use Flarum\Settings\SettingsRepositoryInterface;

class MessageRepository
{
    public $messages_per_fetch = 20;

    /**
     * Get a new query builder for the posts table.
     *
     * @return Builder
     */
    public function query()
    {
        return Message::query();
    }

    /**
     * Find a message by ID
     *
     * @param  int 		$id
     * @param  User 	$actor
     * @return Message
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function findOrFail($id)
    {
        return $this->query()->findOrFail($id);
    }
    
    /**
     * Query for visible messages strictly scoped to the authorized room.
     *
     * @param  Chat     $chat
     * @param  User     $actor
     * @return Builder
     */
    public function queryVisible(Chat $chat, User $actor)
    {
        $query = $this->query();
        $chatId = (int) ($chat->id ?? 0);
        if ($chatId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        // Structural room-isolation invariant: no caller can retrieve rows outside $chat.
        $query->where('chat_id', $chatId);

        $chatUser = $chat->getChatUser($actor);

        if ($chatUser && $chatUser->removed_at) {
            $query->where('created_at', '<=', $chatUser->removed_at);
        }

        if (!$chatUser || !$chatUser->role || $chatUser->removed_at) {
            $query->where(function ($query) use ($actor) {
                $query->whereNull('deleted_by')
                    ->orWhere('deleted_by', $actor->id);
            });
        }

        return $query;
    }

    /**
     * Fetching visible messages around a timestamp within the authorized room.
     *
     * @param  mixed    $time
     * @param  User     $actor
     * @param  Chat     $chat
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function fetch($time, User $actor, Chat $chat)
    {
        try {
            $cursor = new Carbon($time);
        } catch (\Throwable $e) {
            $cursor = Carbon::now();
        }

        $top = $this->queryVisible($chat, $actor)
            ->where('created_at', '>=', $cursor)
            ->limit($this->messages_per_fetch + 1);

        $bottom = $this->queryVisible($chat, $actor)
            ->where('created_at', '<', $cursor)
            ->orderBy('id', 'desc')
            ->limit($this->messages_per_fetch);

        $messages = $top->union($bottom);

        return $messages->get();
    }
}