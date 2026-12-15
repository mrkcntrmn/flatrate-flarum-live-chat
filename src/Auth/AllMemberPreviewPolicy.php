<?php
/*
 * This file is part of flatrate/flarum-live-chat
 */

namespace FlatRate\LiveChat\Auth;

use FlatRate\LiveChat\Catalog\RoomCatalog;
use FlatRate\LiveChat\Chat;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;

/**
 * Persistent owner-controlled all-member Live Chat preview policy.
 *
 * Fail closed: absent, empty, 0, false, or unknown values keep preview OFF.
 * No automatic expiration, schedule, or timer. Preview remains in its persisted
 * state across restarts until explicitly changed by an authorized administrator.
 *
 * General Live precedence:
 *   - Explicit General master OFF (general_live_enabled=0) always denies General
 *     as a higher-priority emergency stop, even while preview is ON.
 *   - Enabling preview via transition(true) captures the preflight General master
 *     baseline and enables General atomically so ordinary members can enter all
 *     46 canonical rooms.
 *   - Disabling preview via transition(false) restores the captured General
 *     baseline first (fail-closed '0' if absent/malformed), then disables preview
 *     and clears the baseline key.
 */
class AllMemberPreviewPolicy
{
    public const SETTING_KEY = 'flatrate-live-chat.all_member_preview_enabled';
    public const GENERAL_BASELINE_KEY = 'flatrate-live-chat.all_member_preview_general_baseline';

    /** @var callable(callable): mixed|null */
    private $transactionRunner;

    public function __construct(
        private ?SettingsRepositoryInterface $settings = null,
        private ?RoomCatalog $catalog = null,
        ?callable $transactionRunner = null
    ) {
        $this->transactionRunner = $transactionRunner;
    }

    /**
     * Strict opt-in parser: only explicit 1/'1'/true/'true' enables.
     *
     * @param mixed $raw
     */
    public static function isEnabledValue($raw): bool
    {
        return GeneralLiveMainRollout::isOptInEnabled($raw);
    }

    public function enabled(): bool
    {
        return self::isEnabledValue($this->raw(self::SETTING_KEY));
    }

    public function eligible(User $actor): bool
    {
        if (!$actor->id) {
            return false;
        }
        if ($this->isSuspended($actor)) {
            return false;
        }

        return $actor->can(ChatAuthorization::PERM_ENABLED);
    }

    /**
     * Exact canonical catalog match: type=1, exact room_key, exact scope_type,
     * and exact scope_key against the embedded 46-room catalog.
     */
    public function canonical(Chat $chat): bool
    {
        if ((int) $chat->type !== 1) {
            return false;
        }
        $roomKey = (string) ($chat->room_key ?? '');
        if ($roomKey === '') {
            return false;
        }
        $entry = $this->roomCatalog()->findByRoomKey($roomKey);
        if (!is_array($entry)) {
            return false;
        }

        $expectedScopeType = (string) ($entry['scopeType'] ?? '');
        $expectedScopeKey = (string) ($entry['scopeKey'] ?? '');
        if ($expectedScopeType === '' || $expectedScopeKey === '') {
            return false;
        }

        return (string) ($chat->scope_type ?? '') === $expectedScopeType
            && (string) ($chat->scope_key ?? '') === $expectedScopeKey;
    }

    public function canonicalBrand(Chat $chat): bool
    {
        if (!$this->canonical($chat)) {
            return false;
        }
        if (GeneralLiveGate::isGeneralLiveRoom($chat)) {
            return false;
        }

        return (string) ($chat->scope_type ?? '') === 'board';
    }

    public function generalMasterEnabled(): bool
    {
        return GeneralLiveGate::isEnabled($this->raw(GeneralLiveGate::SETTING_KEY));
    }

    /**
     * Effective operational state for community-general-live.
     *
     * - Master OFF always denies General (emergency stop wins).
     * - When preview is OFF, if an uncleaned preview baseline of '0' remains
     *   (e.g. direct raw setting edit or interrupted transition), fail closed.
     */
    public function generalEffectiveOperational(): bool
    {
        if (!$this->generalMasterEnabled()) {
            return false;
        }
        if ($this->enabled()) {
            return true;
        }

        $baseline = $this->raw(self::GENERAL_BASELINE_KEY);
        if ($baseline !== null && $baseline !== '' && !self::isEnabledValue($baseline)) {
            return false;
        }

        return true;
    }

    public function permits(User $actor, Chat $chat): bool
    {
        if (!$this->enabled() || !$this->eligible($actor) || !$this->canonical($chat)) {
            return false;
        }

        if (GeneralLiveGate::isGeneralLiveRoom($chat)) {
            return $this->generalEffectiveOperational();
        }

        return $this->canonicalBrand($chat);
    }

    public function permitsCanonicalBrand(User $actor, Chat $chat): bool
    {
        return $this->enabled()
            && $this->eligible($actor)
            && $this->canonicalBrand($chat);
    }

    public function permitsGeneral(User $actor): bool
    {
        return $this->enabled()
            && $this->eligible($actor)
            && $this->generalEffectiveOperational();
    }

    /**
     * Coherent, fail-closed persistent transition for the owner preview switch.
     *
     * Write order is fail-closed even if interrupted without a DB transaction:
     *   OFF -> ON:
     *     1. Persist preflight General baseline (0 or 1).
     *     2. Persist all_member_preview_enabled = 1.
     *     3. Persist general_live_enabled = 1.
     *   ON -> OFF:
     *     1. Restore general_live_enabled to captured baseline (fail-closed 0).
     *     2. Persist all_member_preview_enabled = 0.
     *     3. Delete general_baseline key.
     *
     * Duplicate ON is a no-op so an active emergency General master OFF is never
     * accidentally overridden and the captured baseline is never clobbered.
     *
     * @return array<string,mixed>
     */
    public function transition(bool $targetEnabled): array
    {
        $settings = $this->settingsRepository();

        $this->runInTransaction(function () use ($settings, $targetEnabled): void {
            if ($targetEnabled) {
                if ($this->enabled()) {
                    return;
                }
                // Use effective operational state so an uncleaned baseline='0' is never clobbered to '1'.
                $baseline = $this->generalEffectiveOperational() ? '1' : '0';
                $settings->set(self::GENERAL_BASELINE_KEY, $baseline);
                $settings->set(self::SETTING_KEY, '1');
                $settings->set(GeneralLiveGate::SETTING_KEY, '1');
                return;
            }

            $rawBaseline = $settings->get(self::GENERAL_BASELINE_KEY);
            if (!$this->enabled() && ($rawBaseline === null || $rawBaseline === '')) {
                return;
            }

            // Fail closed: any absent or malformed baseline restores General OFF.
            $restoreGeneral = self::isEnabledValue($rawBaseline) ? '1' : '0';
            $settings->set(GeneralLiveGate::SETTING_KEY, $restoreGeneral);
            $settings->set(self::SETTING_KEY, '0');
            $settings->delete(self::GENERAL_BASELINE_KEY);
        });

        return $this->state();
    }

    /**
     * @return array<string,mixed>
     */
    public function state(): array
    {
        $baseline = $this->raw(self::GENERAL_BASELINE_KEY);

        return [
            'allMemberPreviewEnabled' => $this->enabled(),
            'generalLiveEnabled' => $this->generalMasterEnabled(),
            'generalEffectiveOperational' => $this->generalEffectiveOperational(),
            'generalBaseline' => ($baseline === null || $baseline === '') ? null : (string) $baseline,
            'expiry' => null,
        ];
    }

    private function isSuspended(User $actor): bool
    {
        if (method_exists($actor, 'isSuspended') && $actor->isSuspended()) {
            return true;
        }
        if (!empty($actor->suspended_until)) {
            $until = $actor->suspended_until;
            $ts = $until instanceof \DateTimeInterface ? $until->getTimestamp() : strtotime((string) $until);
            if ($ts && $ts > time()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    private function raw(string $key, $default = null)
    {
        if ($this->settings !== null) {
            return $this->settings->get($key, $default);
        }
        if (function_exists('resolve')) {
            try {
                return resolve(SettingsRepositoryInterface::class)->get($key, $default);
            } catch (\Throwable $e) {
                return $default;
            }
        }

        return $default;
    }

    private function settingsRepository(): SettingsRepositoryInterface
    {
        if ($this->settings !== null) {
            return $this->settings;
        }
        if (function_exists('resolve')) {
            return resolve(SettingsRepositoryInterface::class);
        }

        throw new \RuntimeException('SettingsRepositoryInterface unavailable');
    }

    private function roomCatalog(): RoomCatalog
    {
        if ($this->catalog === null) {
            $this->catalog = new RoomCatalog();
        }

        return $this->catalog;
    }

    private function runInTransaction(callable $fn): void
    {
        if ($this->transactionRunner !== null) {
            ($this->transactionRunner)($fn);
            return;
        }

        $db = null;
        if (function_exists('resolve')) {
            try {
                $candidate = resolve(ConnectionInterface::class);
                if (is_object($candidate) && method_exists($candidate, 'transaction')) {
                    $db = $candidate;
                }
            } catch (\Throwable $e) {
                $db = null;
            }
        }

        // Never catch exceptions thrown inside $db->transaction($fn): propagate
        // rollback errors rather than re-executing outside a transaction.
        if ($db !== null) {
            $db->transaction($fn);
            return;
        }

        $fn();
    }
}
