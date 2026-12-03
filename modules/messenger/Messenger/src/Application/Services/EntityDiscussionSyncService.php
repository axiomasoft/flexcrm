<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAuthorityResolver;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

/**
 * Keeps entity discussion bindings in sync with the crm entity lifecycle (ADR-N28, CF-15):
 *
 * - `core.entity.acl_changed.v1`: per-principal transitions `active -> suspended_by_role | suspended_by_seat | revoked`
 *   fenced by the monotonic `acl_version` (stale events are ignored; messages are never deleted);
 * - EntityAuthority `resolve_access_batch` (outside any transaction, caller budget >= 201 ms): a visible decision with
 *   `acl_version >= last_acl_version` restores `suspended_* -> active` without re-creating the binding, a hidden one
 *   suspends; `revoked` never recovers automatically;
 * - `core.entity.merged.v1`: the source channel becomes `read_only_merged` (merge target recorded), its history is
 *   NOT copied into the target channel and reading it requires the target ACL (CF-15).
 */
final readonly class EntityDiscussionSyncService
{
    public const string EVENT_ACL_CHANGED = 'core.entity.acl_changed.v1';

    public const string EVENT_MERGED = 'core.entity.merged.v1';

    public const string PURPOSE = 'discussion_bind';

    /** Budget assumed for interactive requests that carry no inbound Wire deadline. */
    public const int DEFAULT_PARENT_BUDGET_MS = 2000;

    /** acl_changed principal change -> denial cause. */
    public const array PRINCIPAL_CHANGES = [
        'active_role_missing' => 'role',
        'app_seat_missing' => 'seat',
        'participant_removed' => 'revoke',
        'access_revoked' => 'revoke',
        'access_restored' => 'restore',
    ];

    public function __construct(
        private MessengerTransaction $transactions,
        private EntityChannelRepository $channels,
        private EntitySubscriptions $subscriptions,
        private EntityAuthorityResolver $authority,
    ) {}

    /**
     * Outbox consumer entry point (`messenger.entity_acl_sync`, `messenger.entity_merge_sync`).
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function consume(string $eventType, array $payload, ScopeContext $scope): array
    {
        return match ($eventType) {
            self::EVENT_ACL_CHANGED => $this->onAclChanged($scope, $payload),
            self::EVENT_MERGED => $this->onEntityMerged($scope, $payload) === null ? [] : ['channel_mode' => DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED],
            default => throw new DomainProblem(ProblemCategory::Validation, 'messenger.unsupported_event', sprintf('Unsupported entity lifecycle event "%s".', $eventType)),
        };
    }

    /**
     * Applies `core.entity.acl_changed.v1`. Returns the resulting binding state per affected user.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function onAclChanged(ScopeContext $scope, array $payload): array
    {
        $company = self::uuid($payload['company_id'] ?? null, 'company_id');
        $entity = self::entity($payload['entity_type'] ?? null, $payload['entity_id'] ?? null);
        $aclVersion = $payload['acl_version'] ?? null;
        if (! is_int($aclVersion) || $aclVersion < 0) {
            throw self::invalid('acl_version must be a non-negative integer.');
        }
        $principals = $payload['principals'] ?? [];
        if (! is_array($principals)) {
            throw self::invalid('principals must be a list.');
        }
        if ($entity === null) {
            return [];
        }

        return $this->transactions->run($scope, function () use ($company, $entity, $aclVersion, $principals): array {
            $channel = $this->channels->find($company, $entity, lockForShare: true);
            if ($channel === null) {
                return [];
            }
            $states = [];
            foreach ($principals as $principal) {
                if (! is_array($principal)) {
                    throw self::invalid('Each principal must be an object.');
                }
                $user = self::uuid($principal['user_id'] ?? null, 'principals.user_id');
                $change = self::PRINCIPAL_CHANGES[$principal['change'] ?? ''] ?? null;
                if ($change === null) {
                    throw self::invalid('Unknown principal change.');
                }
                $binding = $this->subscriptions->binding($company, $channel, $user);
                if ($binding === null) {
                    continue;
                }
                $current = $binding['state'];
                if ($aclVersion < $binding['last_acl_version'] || $change === 'restore') {
                    // Stale event, or a restore hint: recovery is only granted by resolve_access_batch.
                    $states[$user] = $current->value;
                    continue;
                }
                $target = $current->deny(
                    hasActiveRole: $change !== 'role',
                    hasAppSeat: $change !== 'seat',
                    explicitRevocation: $change === 'revoke',
                );
                if ($target !== $current && $this->subscriptions->transitionBinding($company, $channel, $user, $current, $target, $aclVersion)) {
                    $states[$user] = $target->value;
                } else {
                    $states[$user] = $current->value;
                }
            }

            return $states;
        });
    }

    /**
     * Applies `core.entity.merged.v1`: the source channel becomes read-only; nothing is moved to the target.
     *
     * @param array<string, mixed> $payload
     */
    public function onEntityMerged(ScopeContext $scope, array $payload): ?EntityChannel
    {
        $company = self::uuid($payload['company_id'] ?? null, 'company_id');
        $source = self::entity($payload['entity_type'] ?? null, $payload['entity_id'] ?? null);
        $target = $payload['merged_into'] ?? null;
        if (! is_array($target) || ! is_string($target['type'] ?? null)
            || preg_match('/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$/D', $target['type']) !== 1) {
            throw self::invalid('merged_into must reference a <domain>.<entity> type and id.');
        }
        $targetId = self::uuid($target['id'] ?? null, 'merged_into.id');
        if ($source === null) {
            return null;
        }
        if ($source->entityTypeKey() === $target['type'] && $source->id === $targetId) {
            throw self::invalid('An entity cannot be merged into itself.');
        }

        return $this->transactions->run(
            $scope,
            fn (): ?EntityChannel => $this->channels->markReadOnlyMerged($company, $source, $target['type'], $targetId),
        );
    }

    /**
     * Reconciles the actor's bindings with the EntityAuthority. The Wire call happens BEFORE the transaction.
     *
     * @param list<EntityReference> $entities
     * @return array<string, string> binding state per EntityReference::key()
     */
    public function reconcileAccess(MessengerAccess $access, array $entities, bool $hasAppSeat, int $parentRemainingMs = self::DEFAULT_PARENT_BUDGET_MS): array
    {
        if ($entities === []) {
            return [];
        }
        $decisions = $this->authority->resolveAccessBatch(
            $access,
            self::PURPOSE,
            array_values(array_map(static fn (EntityReference $entity): array => $entity->authorityRef(), $entities)),
            $parentRemainingMs,
        );

        return $this->transactions->run($access->scope, function () use ($access, $entities, $decisions, $hasAppSeat): array {
            $states = [];
            foreach ($entities as $entity) {
                $decision = $decisions[$entity->entityTypeKey().':'.$entity->id] ?? null;
                $channel = $this->channels->find($access->companyId, $entity, lockForShare: true);
                if ($decision === null || $channel === null) {
                    continue;
                }
                $binding = $this->subscriptions->binding($access->companyId, $channel, $access->actorId);
                if ($binding === null) {
                    continue;
                }
                $current = $binding['state'];
                $aclVersion = $decision['acl_version'] ?? $channel->aclVersion;
                $canRead = $hasAppSeat && $decision['visible'] && in_array('view', $decision['allowed_actions'], true);
                $target = $canRead
                    ? $current->recover(true, $decision['acl_version'], $binding['last_acl_version'])
                    : $current->deny($access->scope->activeRoleId !== null, $hasAppSeat, false);
                if ($target !== $current
                    && $this->subscriptions->transitionBinding($access->companyId, $channel, $access->actorId, $current, $target, max($aclVersion, $binding['last_acl_version']))) {
                    $states[$entity->key()] = $target->value;
                    continue;
                }
                $states[$entity->key()] = $current->value;
            }

            return $states;
        });
    }

    /**
     * CF-15: opening a `read_only_merged` source channel requires the TARGET entity to be visible to the actor.
     * Normal channels are returned unchanged (their own ACL path applies).
     */
    public function authorizeMergedHistory(MessengerAccess $access, EntityChannel $channel, int $parentRemainingMs = self::DEFAULT_PARENT_BUDGET_MS): EntityChannel
    {
        $target = $channel->mergedInto();
        if ($target === null) {
            return $channel;
        }
        $decisions = $this->authority->resolveAccessBatch($access, self::PURPOSE, [$target], $parentRemainingMs);
        $decision = $decisions[$target['type'].':'.$target['id']] ?? null;
        if ($decision === null || $decision['visible'] !== true || ! in_array('view', $decision['allowed_actions'], true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
        }

        return $channel;
    }

    private static function entity(mixed $type, mixed $id): ?EntityReference
    {
        if (! is_string($type) || ! is_string($id)) {
            throw self::invalid('entity_type and entity_id are required.');
        }

        return EntityReference::fromEntityTypeKey($type, $id);
    }

    private static function uuid(mixed $value, string $field): string
    {
        if (! EntityReference::isUuid($value)) {
            throw self::invalid(sprintf('%s must be a canonical UUID.', $field));
        }

        return $value;
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_entity_event', $detail);
    }
}
