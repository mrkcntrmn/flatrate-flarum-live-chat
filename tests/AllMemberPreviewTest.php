<?php

namespace FlatRate\LiveChat\Tests;

use FlatRate\LiveChat\Admin\AdminDashboardService;
use FlatRate\LiveChat\Api\Controllers\AllMemberPreviewController;
use FlatRate\LiveChat\Auth\AllMemberPreviewPolicy;
use FlatRate\LiveChat\Auth\BrandLiveAdminPreview;
use FlatRate\LiveChat\Auth\BrandLiveAvailability;
use FlatRate\LiveChat\Auth\ChatAuthorization;
use FlatRate\LiveChat\Auth\GeneralLiveGate;
use FlatRate\LiveChat\Auth\GeneralLiveMainRollout;
use FlatRate\LiveChat\Auth\MemberBetaGate;
use FlatRate\LiveChat\Catalog\RoomCatalog;
use FlatRate\LiveChat\Chat;
use FlatRate\LiveChat\ChatRepository;
use FlatRate\LiveChat\Provisioner\RoomReconcileSnapshot;
use FlatRate\LiveChat\Realtime\CentrifugoChannelNamer;
use FlatRate\LiveChat\Realtime\CentrifugoClientConfig;
use FlatRate\LiveChat\Realtime\CentrifugoPresenceStatsReader;
use FlatRate\LiveChat\Rollout\RolloutProfile;
use FlatRate\LiveChat\Rollout\RoomAudience;
use FlatRate\LiveChat\Rollout\RoomVisibility;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;

class MutablePreviewSettings implements SettingsRepositoryInterface
{
    public array $writes = [];
    public ?int $failOnWriteCount = null;

    public function __construct(public array $data = [])
    {
    }

    public function all(): array
    {
        return $this->data;
    }

    public function get($key, $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set($key, $value): void
    {
        $this->writes[] = ['op' => 'set', 'key' => $key, 'value' => $value];
        if ($this->failOnWriteCount !== null && count($this->writes) === $this->failOnWriteCount) {
            throw new \RuntimeException('simulated interrupted setting write');
        }
        $this->data[$key] = $value;
    }

    public function delete($key): void
    {
        $this->writes[] = ['op' => 'delete', 'key' => $key];
        if ($this->failOnWriteCount !== null && count($this->writes) === $this->failOnWriteCount) {
            throw new \RuntimeException('simulated interrupted setting delete');
        }
        unset($this->data[$key]);
    }
}

/**
 * FORUM-LIVE-PREVIEW-001: Persistent open-ended all-member Live preview across all 46 canonical rooms.
 */
class AllMemberPreviewTest extends TestCase
{
    private function user(
        ?int $id,
        bool $admin = false,
        bool $moderator = false,
        bool $enabled = true,
        bool $canChat = true,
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
        if ($id && $canChat) {
            $u->permissions[ChatAuthorization::PERM_CHAT] = true;
        }
        if ($suspended) {
            $u->suspended_until = gmdate('c', time() + 3600);
        }

        return $u;
    }

    private function inactiveBeta(MutablePreviewSettings $settings): MemberBetaGate
    {
        $proj = new class {
            public function isActive(User $actor): bool
            {
                return false;
            }
        };

        return new MemberBetaGate($settings, $proj, true);
    }

    private function activeBeta(MutablePreviewSettings $settings): MemberBetaGate
    {
        $proj = new class {
            public function isActive(User $actor): bool
            {
                return true;
            }
        };

        return new MemberBetaGate($settings, $proj, true);
    }

    private function chatFromCatalogEntry(array $entry): Chat
    {
        $chat = new Chat();
        $chat->id = 100;
        $chat->type = 1;
        $chat->room_key = $entry['roomKey'];
        $chat->scope_type = $entry['scopeType'];
        $chat->scope_key = $entry['scopeKey'];
        $isGeneral = $entry['roomKey'] === GeneralLiveGate::ROOM_KEY;
        $chat->visibility = $isGeneral ? RoomVisibility::VISIBLE : RoomVisibility::HIDDEN;
        $chat->audience = $isGeneral ? RoomAudience::MEMBERS : RoomAudience::STAFF_PREVIEW;

        return $chat;
    }

    /** A01: Default absent, malformed, or OFF keeps restricted baseline. */
    public function testDefaultAbsentAndMalformedSettingsFailClosed(): void
    {
        $catalog = new RoomCatalog();
        $member = $this->user(42);
        $general = $this->chatFromCatalogEntry($catalog->findByRoomKey('community-general-live'));
        $audi = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));

        foreach ([null, '', '0', 0, false, 'false', 'yes', '2', 'on', 'enabled'] as $bad) {
            $data = [GeneralLiveGate::SETTING_KEY => '0'];
            if ($bad !== null) {
                $data[AllMemberPreviewPolicy::SETTING_KEY] = $bad;
            }
            $settings = new MutablePreviewSettings($data);
            $policy = new AllMemberPreviewPolicy($settings, $catalog);
            $beta = $this->inactiveBeta($settings);
            $auth = new ChatAuthorization($settings, $beta, $catalog, $policy);
            $mainRollout = new GeneralLiveMainRollout($settings, $beta, $policy);
            $brandAvail = new BrandLiveAvailability($settings, new BrandLiveAdminPreview($settings), $auth);

            $this->assertFalse($policy->enabled(), 'Malformed value must fail closed: ' . var_export($bad, true));
            $this->assertFalse($policy->permits($member, $general));
            $this->assertFalse($policy->permits($member, $audi));
            $this->assertFalse($auth->isGeneralLiveEnabled());
            $this->assertFalse($auth->isRoomVisibleToActor($member, $audi));
            $this->assertFalse($mainRollout->availableTo($member));
            $this->assertFalse($brandAvail->availableTo($member));
        }
    }

    /** A02: Preview ON admits ordinary eligible member to all 46 canonical rooms. */
    public function testAll46CanonicalRoomsAuthorizedForOrdinaryEligibleMemberWhenPreviewOn(): void
    {
        $catalog = new RoomCatalog();
        $rooms = $catalog->rooms();
        $this->assertCount(46, $rooms);

        $settings = new MutablePreviewSettings([
            GeneralLiveGate::SETTING_KEY => '0',
            GeneralLiveMainRollout::USER_LIVE_SETTING_KEY => '0',
            GeneralLiveMainRollout::ADMIN_PREVIEW_SETTING_KEY => '1',
            MemberBetaGate::SETTING_KEY => '1',
            'flatrate-live-chat.live_chats_navigation_enabled' => '0',
        ]);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $policy->transition(true);

        $beta = $this->inactiveBeta($settings);
        $auth = new ChatAuthorization($settings, $beta, $catalog, $policy);
        $mainRollout = new GeneralLiveMainRollout($settings, $beta, $policy);
        $brandAvail = new BrandLiveAvailability($settings, new BrandLiveAdminPreview($settings), $auth);

        $ordinaryMember = $this->user(501, admin: false, moderator: false, enabled: true, canChat: true);

        $this->assertTrue($mainRollout->availableTo($ordinaryMember));
        $this->assertTrue($brandAvail->availableTo($ordinaryMember));
        $this->assertFalse($auth->canPreviewHiddenChatRooms($ordinaryMember));

        foreach ($rooms as $entry) {
            $chat = $this->chatFromCatalogEntry($entry);
            $this->assertTrue($policy->canonical($chat), 'Canonical check failed for ' . $entry['roomKey']);
            $this->assertTrue($policy->permits($ordinaryMember, $chat), 'Preview must permit ' . $entry['roomKey']);
            $this->assertTrue($auth->isRoomVisibleToActor($ordinaryMember, $chat), 'Visibility failed for ' . $entry['roomKey']);
            $auth->assertCanReadRoom($ordinaryMember, $chat);
            $auth->assertCanReadMessages($ordinaryMember, $chat);
            $auth->assertCanSubscribeRealtime($ordinaryMember, $chat);
            $auth->assertCanPost($ordinaryMember, $chat);
        }

        // Legacy flags stay untouched.
        $this->assertSame('0', $settings->get(GeneralLiveMainRollout::USER_LIVE_SETTING_KEY));
        $this->assertSame('0', $settings->get('flatrate-live-chat.live_chats_navigation_enabled'));
    }

    /** A03: Approved beta and staff retain existing access on both ON and OFF, with no extra moderation grant. */
    public function testBetaAndStaffPreservedAcrossOnAndOff(): void
    {
        $catalog = new RoomCatalog();
        $audi = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));
        $settings = new MutablePreviewSettings([
            GeneralLiveGate::SETTING_KEY => '0',
            MemberBetaGate::SETTING_KEY => '1',
        ]);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $activeBeta = $this->activeBeta($settings);
        $auth = new ChatAuthorization($settings, $activeBeta, $catalog, $policy);

        $betaMember = $this->user(601);
        $mod = $this->user(602, moderator: true);

        // Preview OFF: beta and mod can open Audi; beta cannot moderate.
        $this->assertTrue($auth->isRoomVisibleToActor($betaMember, $audi));
        $this->assertTrue($auth->isRoomVisibleToActor($mod, $audi));

        // Preview ON -> OFF: both remain authorized, beta still cannot moderate.
        $policy->transition(true);
        $this->assertTrue($auth->isRoomVisibleToActor($betaMember, $audi));
        $this->assertTrue($auth->isRoomVisibleToActor($mod, $audi));
        $this->expectException(PermissionDeniedException::class);
        try {
            $auth->assertCanModerate($betaMember);
        } finally {
            $policy->transition(false);
            $this->assertTrue($auth->isRoomVisibleToActor($betaMember, $audi));
            $this->assertTrue($auth->isRoomVisibleToActor($mod, $audi));
        }
    }

    /** A04: Guest, suspended, no-view denied; no-chat is read-only. */
    public function testGuestSuspendedNoViewAndReadOnlyBoundaries(): void
    {
        $catalog = new RoomCatalog();
        $audi = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));
        $general = $this->chatFromCatalogEntry($catalog->findByRoomKey('community-general-live'));

        $settings = new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '0']);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $policy->transition(true);

        $beta = $this->inactiveBeta($settings);
        $auth = new ChatAuthorization($settings, $beta, $catalog, $policy);
        $mainRollout = new GeneralLiveMainRollout($settings, $beta, $policy);
        $brandAvail = new BrandLiveAvailability($settings, new BrandLiveAdminPreview($settings), $auth);

        $guest = $this->user(null, enabled: true, canChat: false);
        $suspended = $this->user(701, enabled: true, canChat: true, suspended: true);
        $noView = $this->user(702, enabled: false, canChat: true);
        $readOnly = $this->user(703, enabled: true, canChat: false);

        foreach ([$guest, $suspended, $noView] as $denied) {
            $this->assertFalse($policy->permits($denied, $audi));
            $this->assertFalse($policy->permits($denied, $general));
            $this->assertFalse($auth->isRoomVisibleToActor($denied, $audi));
            $this->assertFalse($mainRollout->availableTo($denied));
            $this->assertFalse($brandAvail->availableTo($denied));
        }

        // Read-only member can read and subscribe, cannot post.
        $auth->assertCanReadRoom($readOnly, $audi);
        $auth->assertCanReadMessages($readOnly, $audi);
        $auth->assertCanSubscribeRealtime($readOnly, $audi);
        $this->expectException(PermissionDeniedException::class);
        $auth->assertCanPost($readOnly, $audi);
    }

    /** A05: Noncanonical, wrong type, wrong scope_type/scope_key, private DM/group all denied. */
    public function testNonCanonicalAndMalformedScopeRoomsDenied(): void
    {
        $catalog = new RoomCatalog();
        $settings = new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '0']);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $policy->transition(true);
        $auth = new ChatAuthorization($settings, $this->inactiveBeta($settings), $catalog, $policy);
        $member = $this->user(801);

        // Unknown room key
        $unknown = new Chat();
        $unknown->type = 1;
        $unknown->room_key = 'fake-brand-live';
        $unknown->scope_type = 'board';
        $unknown->scope_key = 'fake-brand';
        $unknown->visibility = RoomVisibility::HIDDEN;
        $unknown->audience = RoomAudience::STAFF_PREVIEW;
        $this->assertFalse($policy->permits($member, $unknown));
        $this->assertFalse($auth->isRoomVisibleToActor($member, $unknown));

        // Canonical key with wrong scope_key
        $wrongScopeKey = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));
        $wrongScopeKey->scope_key = 'bmw';
        $this->assertFalse($policy->permits($member, $wrongScopeKey));
        $this->assertFalse($auth->isRoomVisibleToActor($member, $wrongScopeKey));

        // Canonical key with wrong scope_type
        $wrongScopeType = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));
        $wrongScopeType->scope_type = 'navigation-group';
        $this->assertFalse($policy->permits($member, $wrongScopeType));
        $this->assertFalse($auth->isRoomVisibleToActor($member, $wrongScopeType));

        // Private DM (type=0)
        $dm = new Chat();
        $dm->type = 0;
        $dm->room_key = 'audi-live';
        $dm->scope_type = 'board';
        $dm->scope_key = 'audi';
        $dm->visibility = RoomVisibility::HIDDEN;
        $dm->audience = RoomAudience::STAFF_PREVIEW;
        $this->assertFalse($policy->permits($member, $dm));
        $this->assertFalse($auth->isRoomVisibleToActor($member, $dm));
    }

    /** A07: Repository hiddenSubscriptionEligible admits subscribed Brand rooms during preview without auto-subscribing. */
    public function testRepositoryHiddenSubscriptionEligibilityParity(): void
    {
        $catalog = new RoomCatalog();
        $audi = $this->chatFromCatalogEntry($catalog->findByRoomKey('audi-live'));
        $settings = new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '0']);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $auth = new ChatAuthorization($settings, $this->inactiveBeta($settings), $catalog, $policy);
        $repo = new ChatRepository($auth);
        $member = $this->user(901);

        // Preview OFF: even subscribed hidden room is ineligible; exact lookup 404s.
        $this->assertFalse($repo->hiddenSubscriptionEligible($member, $audi, true));
        try {
            $repo->retrieveExactAuthorizedHiddenRoom($member, $audi, 'audi-live');
            $this->fail('Expected ModelNotFoundException when preview OFF');
        } catch (ModelNotFoundException $e) {
            $this->assertTrue(true);
        }

        // Preview ON: subscribed is eligible, unsubscribed stays out (no auto-subscribe).
        $policy->transition(true);
        $this->assertTrue($repo->hiddenSubscriptionEligible($member, $audi, true));
        $this->assertFalse($repo->hiddenSubscriptionEligible($member, $audi, false));
        $this->assertSame($audi, $repo->retrieveExactAuthorizedHiddenRoom($member, $audi, 'audi-live'));

        // Preview OFF again: revoked cleanly.
        $policy->transition(false);
        $this->assertFalse($repo->hiddenSubscriptionEligible($member, $audi, true));
    }

    /** A11: Controller authorization, atomic transitions, master emergency stop, idempotency, interrupted transition. */
    public function testControllerAuthorizationAndPrecedenceStateMachine(): void
    {
        $catalog = new RoomCatalog();
        $settings = new MutablePreviewSettings([
            GeneralLiveGate::SETTING_KEY => '0',
            GeneralLiveMainRollout::USER_LIVE_SETTING_KEY => '0',
            MemberBetaGate::SETTING_KEY => '1',
        ]);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $auth = new ChatAuthorization($settings, $this->inactiveBeta($settings), $catalog, $policy);
        $controller = new AllMemberPreviewController($auth, $policy);

        // Non-admins denied (guest, member, moderator, suspended admin).
        foreach ([
            $this->user(null),
            $this->user(1001),
            $this->user(1002, moderator: true),
            $this->user(1003, admin: true, suspended: true),
        ] as $deniedActor) {
            $req = (new ServerRequest())->withAttribute('actor', $deniedActor)->withParsedBody(['enabled' => true]);
            $res = $controller->handle($req);
            $this->assertSame(403, $res->getStatusCode());
            $this->assertFalse($policy->enabled());
        }

        $admin = $this->user(1, admin: true);

        // Invalid payload -> 400.
        $badReq = (new ServerRequest())->withAttribute('actor', $admin)->withParsedBody(['enabled' => 'yes']);
        $this->assertSame(400, $controller->handle($badReq)->getStatusCode());

        // Admin turns preview ON.
        $onReq = (new ServerRequest())->withAttribute('actor', $admin)->withParsedBody(['enabled' => true]);
        $onRes = $controller->handle($onReq);
        $this->assertSame(200, $onRes->getStatusCode());
        $onBody = json_decode((string) $onRes->getBody(), true);
        $this->assertTrue($onBody['ok']);
        $this->assertTrue($onBody['allMemberPreviewEnabled']);
        $this->assertTrue($onBody['generalLiveEnabled']);
        $this->assertTrue($onBody['generalEffectiveOperational']);
        $this->assertSame('0', $onBody['generalBaseline']);
        $this->assertNull($onBody['expiry']);

        // Emergency General master OFF while preview ON -> General denied immediately.
        $settings->set(GeneralLiveGate::SETTING_KEY, '0');
        $this->assertTrue($policy->enabled());
        $this->assertFalse($policy->generalEffectiveOperational());
        $this->assertFalse($auth->isGeneralLiveEnabled());

        // Duplicate ON does NOT override emergency General master OFF or clobber baseline.
        $dupOnRes = $controller->handle($onReq);
        $this->assertSame(200, $dupOnRes->getStatusCode());
        $this->assertFalse($policy->generalEffectiveOperational());
        $this->assertSame('0', $settings->get(AllMemberPreviewPolicy::GENERAL_BASELINE_KEY));

        // Admin turns preview OFF -> restores General baseline '0' and clears baseline key.
        $offReq = (new ServerRequest())->withAttribute('actor', $admin)->withParsedBody(['enabled' => false]);
        $offRes = $controller->handle($offReq);
        $this->assertSame(200, $offRes->getStatusCode());
        $offBody = json_decode((string) $offRes->getBody(), true);
        $this->assertFalse($offBody['allMemberPreviewEnabled']);
        $this->assertFalse($offBody['generalLiveEnabled']);
        $this->assertFalse($offBody['generalEffectiveOperational']);
        $this->assertNull($offBody['generalBaseline']);
        $this->assertSame('0', $settings->get(GeneralLiveGate::SETTING_KEY));
        $this->assertNull($settings->get(AllMemberPreviewPolicy::GENERAL_BASELINE_KEY));
        // Unrelated settings untouched.
        $this->assertSame('0', $settings->get(GeneralLiveMainRollout::USER_LIVE_SETTING_KEY));
        $this->assertSame('1', $settings->get(MemberBetaGate::SETTING_KEY));
    }

    /** A11/A13: Interrupted writes and direct raw OFF fail closed; persisted setting survives fresh instances. */
    public function testInterruptedTransitionFailsClosedAndRestartPersistenceHolds(): void
    {
        $catalog = new RoomCatalog();

        // Simulate interrupted ON after write #2 (baseline=0, preview=1, general still 0).
        $settings = new MutablePreviewSettings([GeneralLiveGate::SETTING_KEY => '0']);
        $settings->failOnWriteCount = 3;
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        try {
            $policy->transition(true);
            $this->fail('Expected simulated write failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('simulated', $e->getMessage());
        }
        // General stayed OFF (fail-closed) despite interrupted transition.
        $this->assertFalse($policy->generalEffectiveOperational());
        $settings->failOnWriteCount = null;

        // Clean OFF converges back to baseline.
        $policy->transition(false);
        $this->assertFalse($policy->enabled());
        $this->assertFalse($policy->generalEffectiveOperational());

        // Simulate clean ON, then raw direct write of preview=0 without clearing baseline.
        $policy->transition(true);
        $settings->set(AllMemberPreviewPolicy::SETTING_KEY, '0');
        // Fresh instance after "restart": General STILL fails closed because baseline='0' remains!
        $restartedPolicy = new AllMemberPreviewPolicy($settings, $catalog);
        $this->assertFalse($restartedPolicy->enabled());
        $this->assertFalse($restartedPolicy->generalEffectiveOperational());

        // Re-enabling directly after raw OFF must preserve baseline='0', not clobber to '1'.
        $restartedPolicy->transition(true);
        $this->assertSame('0', $settings->get(AllMemberPreviewPolicy::GENERAL_BASELINE_KEY));
        $restartedPolicy->transition(false);
        $this->assertSame('0', $settings->get(GeneralLiveGate::SETTING_KEY));
        $this->assertFalse($restartedPolicy->generalEffectiveOperational());

        // Clean ON -> fresh instance after "restart" persists ON with no expiry.
        $restartedPolicy->transition(true);
        $afterRestart = new AllMemberPreviewPolicy($settings, $catalog);
        $this->assertTrue($afterRestart->enabled());
        $this->assertTrue($afterRestart->generalEffectiveOperational());
        $this->assertNull($afterRestart->state()['expiry']);
    }

    /** A14: AdminDashboardService reports allMemberPreviewEnabled gate accurately and stays read-only. */
    public function testAdminDashboardReportsAllMemberPreviewGate(): void
    {
        $catalog = new RoomCatalog();
        $rollout = new RolloutProfile();
        $settings = new MutablePreviewSettings([
            AdminDashboardService::ENABLED_SETTING_KEY => '1',
            GeneralLiveGate::SETTING_KEY => '0',
            MemberBetaGate::SETTING_KEY => '1',
        ]);
        $policy = new AllMemberPreviewPolicy($settings, $catalog);
        $auth = new ChatAuthorization($settings, $this->inactiveBeta($settings), $catalog, $policy);
        $service = new AdminDashboardService(
            $catalog,
            $rollout,
            new RoomReconcileSnapshot($catalog, $rollout),
            $settings,
            new CentrifugoChannelNamer($auth),
            new CentrifugoPresenceStatsReader(CentrifugoClientConfig::fromEnvironment()),
            static fn (): array => [],
            static fn (array $ids, int $now): array => [],
            static fn (): int => 1765739000
        );

        $before = $service->snapshot();
        $this->assertFalse($before['gates']['allMemberPreviewEnabled']);
        $this->assertFalse($before['gates']['generalLiveEnabled']);

        $policy->transition(true);
        $after = $service->snapshot();
        $this->assertTrue($after['gates']['allMemberPreviewEnabled']);
        $this->assertTrue($after['gates']['generalLiveEnabled']);
        $generalRow = array_values(array_filter($after['rooms'], fn ($r) => $r['roomKey'] === 'community-general-live'))[0];
        $audiRow = array_values(array_filter($after['rooms'], fn ($r) => $r['roomKey'] === 'audi-live'))[0];
        $this->assertTrue($generalRow['effectiveAvailability']['allMemberPreview']);
        $this->assertTrue($generalRow['effectiveAvailability']['broadMember']);
        $this->assertTrue($audiRow['effectiveAvailability']['allMemberPreview']);
        $this->assertTrue($audiRow['effectiveAvailability']['broadMember']);
    }
}
