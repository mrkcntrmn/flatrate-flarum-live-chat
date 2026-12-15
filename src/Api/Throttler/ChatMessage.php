<?php
/*
 * This file is part of flatrate/flarum-live-chat
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlatRate\LiveChat\Api\Throttler;

use DateTime;
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use FlatRate\LiveChat\Message;

/**
 * Floodgate bound to FlatRate chat message routes (not discussions/posts).
 */
class ChatMessage
{
    protected $settings;

    public function __construct(SettingsRepositoryInterface $settings)
    {
        $this->settings = $settings;
    }

    public function __invoke($request): ?bool
    {
        $routeName = $request->getAttribute('routeName');
        $chatRoutes = [
            'neonchat.chatmessages.post',
            'flatrate-live-chat.chatmessages.post',
        ];

        // Flarum ThrottleApi: false overrides ALL throttlers; only return true
        // when the actor exceeds the chat floodgate limit, and null otherwise.
        if (!in_array($routeName, $chatRoutes, true)) {
            return null;
        }

        try {
            $actor = RequestUtil::getActor($request);
        } catch (\Throwable $e) {
            $actor = $request->getAttribute('actor');
        }

        if (!$actor || !$actor->id) {
            return null;
        }

        $number = (int) $this->settings->get('flatrate-live-chat.settings.floodgate.number');
        $time = trim((string) ($this->settings->get('flatrate-live-chat.settings.floodgate.time') ?: '10 seconds'));

        if ($number <= 0) {
            return null;
        }

        try {
            $since = new DateTime('-' . $time);
        } catch (\Throwable $e) {
            $since = new DateTime('-10 seconds');
        }

        $count = Message::where('created_at', '>=', $since)
            ->where('user_id', $actor->id)
            ->count();

        // Return true when throttled; null allows other throttlers to run.
        return $count >= $number ? true : null;
    }
}
