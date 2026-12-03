<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Reversible 4-state lifecycle of a per-user entity discussion binding (ADR-N28, CF-15), replacing the former
 * eternal boolean revocation flag, plus the channel-level `normal | read_only_merged` mode.
 *
 * ```
 * active ──► suspended_by_role ──► active      (role returned + resolve_access_batch acl_version >= last)
 * active ──► suspended_by_seat ──► active      (AppSeat granted + resolve_access_batch acl_version >= last)
 * active | suspended_* ──► revoked             (explicit revocation / participant removed; terminal)
 * revoked ──► active                           (ONLY explicit re-adding, never automatic)
 * ```
 *
 * Suspensions never delete messages; `read_only_merged` never moves history into the merge target.
 */
enum DiscussionBindingState: string
{
    case Active = 'active';
    case SuspendedByRole = 'suspended_by_role';
    case SuspendedBySeat = 'suspended_by_seat';
    case Revoked = 'revoked';

    public const string CHANNEL_MODE_NORMAL = 'normal';

    public const string CHANNEL_MODE_READ_ONLY_MERGED = 'read_only_merged';

    /** @var list<string> */
    public const array CHANNEL_MODES = [self::CHANNEL_MODE_NORMAL, self::CHANNEL_MODE_READ_ONLY_MERGED];

    #[\NoDiscard]
    public function allowsAccess(): bool
    {
        return $this === self::Active;
    }

    #[\NoDiscard]
    public function isSuspended(): bool
    {
        return $this === self::SuspendedByRole || $this === self::SuspendedBySeat;
    }

    #[\NoDiscard]
    public function isTerminal(): bool
    {
        return $this === self::Revoked;
    }

    /**
     * Automatic transitions driven by ACL events and EntityAuthority decisions; `revoked` only leaves through an
     * explicit re-adding of the participant.
     */
    #[\NoDiscard]
    public function canTransitionTo(self $target, bool $explicitReinstatement = false): bool
    {
        if ($target === $this) {
            return true;
        }

        return match ($this) {
            self::Active => $target !== self::Active,
            self::SuspendedByRole, self::SuspendedBySeat => true,
            self::Revoked => $explicitReinstatement && $target === self::Active,
        };
    }

    #[\NoDiscard]
    public function transitionTo(self $target, bool $explicitReinstatement = false): self
    {
        if (! $this->canTransitionTo($target, $explicitReinstatement)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'messenger.binding_transition_forbidden',
                detail: sprintf('Discussion binding cannot move from "%s" to "%s" automatically.', $this->value, $target->value),
            );
        }

        return $target;
    }

    /**
     * Target state of a denial. Explicit revocation is terminal; a missing active role or AppSeat is reversible.
     * An anti-oracle `visible: false` without a locally known cause is treated as a role-derived suspension, so only
     * explicit revocation events can ever produce the terminal state.
     */
    #[\NoDiscard]
    public static function fromDenial(bool $hasActiveRole, bool $hasAppSeat, bool $explicitRevocation): self
    {
        return match (true) {
            $explicitRevocation => self::Revoked,
            ! $hasActiveRole => self::SuspendedByRole,
            ! $hasAppSeat => self::SuspendedBySeat,
            default => self::SuspendedByRole,
        };
    }

    /**
     * Applies a denial to the current state (a revoked binding stays revoked).
     */
    #[\NoDiscard]
    public function deny(bool $hasActiveRole, bool $hasAppSeat, bool $explicitRevocation): self
    {
        if ($this === self::Revoked) {
            return self::Revoked;
        }

        return $this->transitionTo(self::fromDenial($hasActiveRole, $hasAppSeat, $explicitRevocation));
    }

    /**
     * Recovery after `resolve_access_batch`: a suspended binding returns to `active` only for a visible decision whose
     * `acl_version` is not older than the version that caused the suspension. Revoked bindings never auto-recover.
     */
    #[\NoDiscard]
    public function recover(bool $visible, ?int $aclVersion, int $lastAclVersion): self
    {
        if (! $this->isSuspended() || ! $visible || $aclVersion === null || $aclVersion < $lastAclVersion) {
            return $this;
        }

        return self::Active;
    }

    public static function assertChannelMode(string $channelMode): void
    {
        if (! in_array($channelMode, self::CHANNEL_MODES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'messenger.invalid_channel_mode',
                detail: sprintf('Unknown entity channel mode "%s".', $channelMode),
            );
        }
    }

    /**
     * Writes (messages, reactions, subscriptions) are forbidden in a `read_only_merged` channel (CF-15).
     */
    public static function assertChannelWritable(string $channelMode): void
    {
        self::assertChannelMode($channelMode);
        if ($channelMode === self::CHANNEL_MODE_READ_ONLY_MERGED) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'messenger.channel_read_only_merged',
                detail: 'Entity discussion channel is read-only after the entity was merged.',
            );
        }
    }
}
