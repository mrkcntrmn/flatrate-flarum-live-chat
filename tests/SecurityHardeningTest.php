<?php

namespace FlatRate\LiveChat\Tests;

use FlatRate\LiveChat\Auth\ChatAuthorization;
use FlatRate\LiveChat\Auth\GeneralLiveGate;
use FlatRate\LiveChat\Chat;
use FlatRate\LiveChat\ChatRepository;
use FlatRate\LiveChat\Commands\EditMessage;
use FlatRate\LiveChat\Commands\EditMessageHandler;
use FlatRate\LiveChat\Commands\FetchMessage;
use FlatRate\LiveChat\Commands\FetchMessageHandler;
use FlatRate\LiveChat\Message;
use FlatRate\LiveChat\MessageRepository;
use FlatRate\LiveChat\MessageValidator;
use FlatRate\LiveChat\Realtime\CentrifugoClientConfig;
use FlatRate\LiveChat\Realtime\CentrifugoSecretResolver;
use FlatRate\LiveChat\Rollout\RoomAudience;
use FlatRate\LiveChat\Rollout\RoomVisibility;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use PHPUnit\Framework\TestCase;

/**
 * Recording query builder stub to assert structural SQL constraints on MessageRepository::queryVisible().
 */
class RecordingMessageBuilder
{
    public array $wheres = [];
    public array $whereRaws = [];
    public array $whereIns = [];

    public function where($column, $operator = null, $value = null): self
    {
        if (is_callable($column)) {
            $nested = new self();
            $column($nested);
            $this->wheres[] = ['nested', $nested->wheres];
            return $this;
        }
        $this->wheres[] = [$column, $operator, $value];
        return $this;
    }

    public function orWhere($column, $operator = null, $value = null): self
    {
        $this->wheres[] = ['or', $column, $operator, $value];
        return $this;
    }

    public function whereNull($column): self
    {
        $this->wheres[] = ['null', $column];
        return $this;
    }

    public function whereRaw($sql): self
    {
        $this->whereRaws[] = $sql;
        return $this;
    }

    public function whereIn($column, array $values): self
    {
        $this->whereIns[] = [$column, $values];
        return $this;
    }

    public function get(): EloquentCollection
    {
        return new EloquentCollection();
    }
}

class RecordingMessageRepository extends MessageRepository
{
    public ?RecordingMessageBuilder $lastBuilder = null;

    public function query()
    {
        $this->lastBuilder = new RecordingMessageBuilder();
        return $this->lastBuilder;
    }
}

class FakeChatWithPivot extends Chat
{
    public ?object $fakePivot = null;

    public function getChatUser(User $user)
    {
        return $this->fakePivot;
    }
}

/**
 * FORUM-LIVE-SECURITY-001: Room-scoped message isolation, mutation authorization, and realtime TTL ceilings.
 */
class SecurityHardeningTest extends TestCase
{
    private function user(
        ?int $id,
        bool $admin = false,
        bool $moderator = false,
        bool $enabled = true,
        bool $canEdit = true,
        bool $canDelete = true,
        bool $suspended = false
    ): User {
        $u = new User($id);
        $u->isAdmin = $admin;
        $u->permissions = [];
        if ($enabled) {
            $u->permissions[ChatAuthorization::PERM_ENABLED] = true;
        }
        if ($moderator) {
            $u->permissions[ChatAuthorization::PERM_MODERATE] = true;
        }
        if ($canEdit) {
            $u->permissions['flatrate-live-chat.permissions.edit'] = true;
        }
        if ($canDelete) {
            $u->permissions['flatrate-live-chat.permissions.delete'] = true;
        }
        if ($suspended) {
            $u->suspended_until = gmdate('c', time() + 3600);
        }

        return $u;
    }

    private function generalChat(int $id = 43, ?object $pivot = null): FakeChatWithPivot
    {
        $chat = new FakeChatWithPivot();
        $chat->id = $id;
        $chat->type = 1;
        $chat->room_key = GeneralLiveGate::ROOM_KEY;
        $chat->scope_type = 'navigation-group';
        $chat->scope_key = 'community';
        $chat->visibility = RoomVisibility::VISIBLE;
        $chat->audience = RoomAudience::MEMBERS;
        $chat->fakePivot = $pivot;

        return $chat;
    }

    /** SEC-01: queryVisible structurally enforces chat_id and fails closed on empty chat id. */
    public function testQueryVisibleAlwaysScopesToAuthorizedRoomAndFailsClosedWithoutChatId(): void
    {
        $repo = new RecordingMessageRepository();
        $actor = $this->user(55);

        $chat = $this->generalChat(43);
        $repo->queryVisible($chat, $actor);

        $this->assertNotNull($repo->lastBuilder);
        $this->assertContains(['chat_id', 43, null], $repo->lastBuilder->wheres);
        $this->assertEmpty($repo->lastBuilder->whereRaws);

        // Missing / zero chat id must fail closed with 1 = 0.
        $emptyChat = $this->generalChat(0);
        $repo->queryVisible($emptyChat, $actor);
        $this->assertContains('1 = 0', $repo->lastBuilder->whereRaws);
    }

    /** SEC-01: queryVisible applies removed_at historical cutoff consistently for all retrieval modes. */
    public function testQueryVisibleAppliesRemovedAtCutoffConsistently(): void
    {
        $repo = new RecordingMessageRepository();
        $actor = $this->user(55);
        $removedAt = '2026-12-10 12:00:00';
        $pivot = (object) ['role' => 0, 'removed_at' => $removedAt];
        $chat = $this->generalChat(43, $pivot);

        $repo->queryVisible($chat, $actor);
        $this->assertContains(['chat_id', 43, null], $repo->lastBuilder->wheres);
        $this->assertContains(['created_at', '<=', $removedAt], $repo->lastBuilder->wheres);
    }

    /** SEC-01: FetchMessageHandler sanitizes, deduplicates, bounds array IDs, and routes through room-scoped queryVisible. */
    public function testFetchMessageHandlerBoundsAndScopesArrayQuery(): void
    {
        $msgRepo = new RecordingMessageRepository();
        $chat = $this->generalChat(43);
        $actor = $this->user(55);
        $auth = new ChatAuthorization(new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '1']));

        $chatRepo = new class($auth, $chat) extends ChatRepository {
            public function __construct(ChatAuthorization $auth, private Chat $fixedChat)
            {
                parent::__construct($auth);
            }

            public function findOrFail($id, $actor)
            {
                return $this->fixedChat;
            }
        };

        $handler = new FetchMessageHandler($msgRepo, $chatRepo, $auth);

        // Oversized & dirty ID list: only positive ints up to MAX_QUERY_IDS are queried, strictly within chat_id=43.
        $rawIds = array_merge(['abc', -5, 0, '10', 10], range(1, 150));
        $handler->handle(new FetchMessage($rawIds, $actor, 43));

        $this->assertNotNull($msgRepo->lastBuilder);
        $this->assertContains(['chat_id', 43, null], $msgRepo->lastBuilder->wheres);
        $this->assertCount(1, $msgRepo->lastBuilder->whereIns);
        $this->assertSame('id', $msgRepo->lastBuilder->whereIns[0][0]);
        $this->assertCount(FetchMessageHandler::MAX_QUERY_IDS, $msgRepo->lastBuilder->whereIns[0][1]);

        // Empty / invalid-only ID list returns empty collection without querying.
        $msgRepo->lastBuilder = null;
        $empty = $handler->handle(new FetchMessage(['bad', 0, -1], $actor, 43));
        $this->assertCount(0, $empty);
        $this->assertNull($msgRepo->lastBuilder);
    }

    /** SEC-02: CentrifugoClientConfig enforces 300s upper ceiling on connection and subscription TTLs. */
    public function testCentrifugoClientConfigEnforcesMaxTtlCeiling(): void
    {
        $prevConn = getenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_CONNECTION_TTL');
        $prevSub = getenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_SUBSCRIPTION_TTL');

        try {
            // Excessive env values clamp deterministically to 300s.
            putenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_CONNECTION_TTL=86400');
            putenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_SUBSCRIPTION_TTL=9999');
            $clamped = CentrifugoClientConfig::fromEnvironment('/nonexistent-sec001-test-dir');
            $this->assertSame(300, $clamped->connectionTokenTtl());
            $this->assertSame(300, $clamped->subscriptionTokenTtl());
            $this->assertTrue($clamped->diagnostic()['connectionTokenTtlClamped']);
            $this->assertTrue($clamped->diagnostic()['subscriptionTokenTtlClamped']);

            // Valid shorter TTLs are preserved without clamping.
            putenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_CONNECTION_TTL=120');
            putenv('FLATRATE_LIVE_CHAT_CENTRIFUGO_SUBSCRIPTION_TTL=60');
            $short = CentrifugoClientConfig::fromEnvironment('/nonexistent-sec001-test-dir');
            $this->assertSame(120, $short->connectionTokenTtl());
            $this->assertSame(60, $short->subscriptionTokenTtl());
            $this->assertFalse($short->diagnostic()['connectionTokenTtlClamped']);
            $this->assertFalse($short->diagnostic()['subscriptionTokenTtlClamped']);
        } finally {
            putenv($prevConn === false ? 'FLATRATE_LIVE_CHAT_CENTRIFUGO_CONNECTION_TTL' : "FLATRATE_LIVE_CHAT_CENTRIFUGO_CONNECTION_TTL={$prevConn}");
            putenv($prevSub === false ? 'FLATRATE_LIVE_CHAT_CENTRIFUGO_SUBSCRIPTION_TTL' : "FLATRATE_LIVE_CHAT_CENTRIFUGO_SUBSCRIPTION_TTL={$prevSub}");
        }

        // Direct construction above ceiling fails isComplete().
        $over = new CentrifugoClientConfig(
            websocketUrl: 'wss://realtime.flatrate.wiki/connection/websocket',
            publishApiUrl: 'https://realtime.flatrate.wiki/api/publish',
            edgeKey: 'edge',
            apiKey: 'api',
            jwtPrivateKey: 'pem',
            connectionTokenTtl: 600,
            subscriptionTokenTtl: 300,
            edgeKeySource: CentrifugoSecretResolver::SOURCE_ENV_VALUE,
            apiKeySource: CentrifugoSecretResolver::SOURCE_ENV_VALUE,
            jwtPrivateKeySource: CentrifugoSecretResolver::SOURCE_ENV_VALUE
        );
        $this->assertFalse($over->isComplete());
    }

    /** SEC-03: EditMessageHandler enforces guest, suspension, empty-action, room-ACL, and removed-member denials without dispatching events. */
    public function testEditMessageHandlerEnforcesActorSuspensionRoomAclAndActions(): void
    {
        $dispatched = 0;
        $events = $this->createMock(Dispatcher::class);
        $events->method('dispatch')->willReturnCallback(function () use (&$dispatched) {
            $dispatched++;
        });
        $validator = $this->createMock(MessageValidator::class);

        $msg = new Message();
        $msg->id = 77;
        $msg->chat_id = 43;
        $msg->user_id = 55;
        $msg->type = 0;
        $msg->message = 'original';

        $msgRepo = new class($msg) extends MessageRepository {
            public function __construct(private Message $fixedMsg)
            {
            }

            public function findOrFail($id)
            {
                return $this->fixedMsg;
            }
        };

        $chat = $this->generalChat(43);
        $settings = new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '1']);
        $auth = new ChatAuthorization($settings);
        $chatRepo = new class($auth, $chat) extends ChatRepository {
            public function __construct(ChatAuthorization $auth, private Chat $fixedChat)
            {
                parent::__construct($auth);
            }

            public function findOrFail($id, $actor)
            {
                return $this->fixedChat;
            }
        };

        $handler = new EditMessageHandler($msgRepo, $validator, $chatRepo, $events, $auth);

        // 1. Empty / unknown actions rejected without DB write or Saved event.
        try {
            $handler->handle(new EditMessage(77, $this->user(55), ['attributes' => ['actions' => []]]));
            $this->fail('Expected PermissionDeniedException on empty actions');
        } catch (PermissionDeniedException $e) {
            $this->assertSame(0, $dispatched);
        }

        // 2. Suspended owner denied edit.
        try {
            $handler->handle(new EditMessage(77, $this->user(55, suspended: true), ['attributes' => ['actions' => ['msg' => 'hacked']]]));
            $this->fail('Expected PermissionDeniedException for suspended owner');
        } catch (PermissionDeniedException $e) {
            $this->assertSame(0, $dispatched);
        }

        // 3. Guest denied edit.
        try {
            $handler->handle(new EditMessage(77, $this->user(null), ['attributes' => ['actions' => ['msg' => 'hacked']]]));
            $this->fail('Expected PermissionDeniedException for guest');
        } catch (PermissionDeniedException $e) {
            $this->assertSame(0, $dispatched);
        }

        // 4. General master OFF denies edit even for owner.
        $settings->set(GeneralLiveGate::SETTING_KEY, '0');
        try {
            $handler->handle(new EditMessage(77, $this->user(55), ['attributes' => ['actions' => ['msg' => 'while-off']]]));
            $this->fail('Expected PermissionDeniedException when General master is OFF');
        } catch (PermissionDeniedException $e) {
            $this->assertSame(0, $dispatched);
        }

        // 5. Removed non-moderator member denied edit.
        $settings->set(GeneralLiveGate::SETTING_KEY, '1');
        $chat->fakePivot = (object) ['role' => 0, 'removed_at' => '2026-12-10 12:00:00'];
        try {
            $handler->handle(new EditMessage(77, $this->user(55), ['attributes' => ['actions' => ['msg' => 'after-removal']]]));
            $this->fail('Expected PermissionDeniedException for removed member');
        } catch (PermissionDeniedException $e) {
            $this->assertSame(0, $dispatched);
        }
    }
}
