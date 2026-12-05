<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapter;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapterRegistry;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\RegisteredEntityType;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Receiver side of the cross-cell EntityAuthority contract (S01 §3, CF-10, CF-14).
 *
 * Invariants:
 * - batches carry 1..100 items (`entities.batch_limit_exceeded`, 400);
 * - the receiver admits a call only with `FlexCrm-Deadline-Remaining-Ms >= 151` (150 ms reserve), otherwise it
 *   raises `entities.deadline_budget_exhausted` (504), which ProblemProjector signs as a HMAC Wire rejection;
 * - callers dispatch only with a parent budget `>= 201` ms and never narrow it into a fixed 30..150 ms window;
 * - actor, active role and licensed app slots come exclusively from the signed OperationContext (`FlexCrm-Context`);
 * - a hidden decision (no access OR not found) is byte-for-byte the canonical
 *   `{visible: false, allowed_actions: [], acl_version: null, lifecycle_state: null, principal_group_urn: null}`.
 */
final readonly class EntityAuthorityService
{
    public const int MAX_BATCH_ITEMS = 100;

    public const int RECEIVER_MIN_BUDGET_MS = ExposeWire::MIN_RECEIVER_BUDGET_MS;

    public const int CALLER_MIN_BUDGET_MS = ExposeWire::MIN_CALLER_BUDGET_MS;

    /** Fixed per-hop transport overhead deducted from the parent budget (never a clamp). */
    public const int HOP_OVERHEAD_MS = self::CALLER_MIN_BUDGET_MS - self::RECEIVER_MIN_BUDGET_MS;

    public const array PURPOSES = ['discussion_bind', 'drive_bind', 'feed_attach', 'rag_citation', 'relation_link'];

    /** Identity / scope fields that must never be accepted from a request body (S11 boundary projection). */
    public const array FORBIDDEN_BODY_FIELDS = [
        'tenant_id', 'account_id', 'company_id', 'active_company_id', 'actor_id', 'actor_user_id',
        'active_role_id', 'licensed_app_slots', 'scope', 'grants', 'policy_epoch', 'incarnation',
    ];

    public const string BASE_PLAN_SLOT = 'plan:base';

    /** @var Closure(): int */
    private Closure $monotonicNowNs;

    /**
     * @param (Closure(): int)|null $monotonicNowNs monotonic clock (hrtime) in nanoseconds
     */
    public function __construct(
        private EntityTypeRegistry $types,
        private ?EntityAccessAdapterRegistry $adapters = null,
        ?Closure $monotonicNowNs = null,
    ) {
        $this->monotonicNowNs = $monotonicNowNs ?? static fn (): int => (int) hrtime(true);
    }

    /**
     * Receiver admission: rejects with a (signed) 504 when less than 151 ms of the propagated budget remain.
     */
    public function admitInbound(OperationContext $ctx): int
    {
        $remaining = $ctx->remainingBudgetMs(($this->monotonicNowNs)());
        if ($remaining < self::RECEIVER_MIN_BUDGET_MS) {
            throw self::deadlineExhausted($remaining, self::RECEIVER_MIN_BUDGET_MS);
        }

        return $remaining;
    }

    /**
     * Caller admission: returns the outbound budget (`parent - 50 ms` hop overhead, unclamped) or throws without
     * any network I/O when the parent has less than 201 ms left.
     */
    #[\NoDiscard]
    public static function assertCallerBudget(int $parentRemainingMs): int
    {
        if ($parentRemainingMs < self::CALLER_MIN_BUDGET_MS) {
            throw self::deadlineExhausted($parentRemainingMs, self::CALLER_MIN_BUDGET_MS);
        }

        return $parentRemainingMs - self::HOP_OVERHEAD_MS;
    }

    /**
     * Runs `$send(int $outboundBudgetMs)` only when the parent budget admits a Wire hop.
     *
     * @template T
     * @param Closure(int): T $send
     * @return T
     */
    public static function dispatchWithinBudget(int $parentRemainingMs, Closure $send): mixed
    {
        $outbound = self::assertCallerBudget($parentRemainingMs);

        return $send($outbound);
    }

    public static function assertBatchSize(int $count): void
    {
        if ($count < 1 || $count > self::MAX_BATCH_ITEMS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.batch_limit_exceeded',
                detail: sprintf('EntityAuthority batches must contain 1..%d items, got %d.', self::MAX_BATCH_ITEMS, $count),
                context: ['max_items' => self::MAX_BATCH_ITEMS, 'items' => $count],
                httpStatusOverride: 400,
            );
        }
    }

    /**
     * Validates one raw `{type, id[, min_acl_version]}` item (or DTO), rejecting smuggled identity fields.
     *
     * @param array<array-key, mixed>|object $item
     */
    #[\NoDiscard]
    public static function parseRequestItem(array|object $item, bool $allowMinAclVersion = true): EntityAccessRequestItem
    {
        if (is_object($item)) {
            $item = get_object_vars($item);
            if (($item['min_acl_version'] ?? null) === null) {
                unset($item['min_acl_version']);
            }
        }
        foreach (array_keys($item) as $field) {
            if (in_array($field, self::FORBIDDEN_BODY_FIELDS, true)) {
                throw self::invalid(sprintf('Field "%s" is taken from the signed FlexCrm-Context and must not appear in the body.', (string) $field));
            }
            if (! in_array($field, $allowMinAclVersion ? ['type', 'id', 'min_acl_version'] : ['type', 'id'], true)) {
                throw self::invalid(sprintf('Unknown item field "%s".', (string) $field));
            }
        }
        $type = $item['type'] ?? null;
        $id = $item['id'] ?? null;
        $min = $item['min_acl_version'] ?? null;
        if (! is_string($type) || ! is_string($id) || ($min !== null && (! is_int($min) || $min < 0))) {
            throw self::invalid('Each item requires string "type", string "id" and an optional non-negative integer "min_acl_version".');
        }
        try {
            return new EntityAccessRequestItem(EntityTypeKey::fromString($type), UuidV7::fromString($id), $min);
        } catch (InvalidArgumentException $error) {
            throw self::invalid($error->getMessage());
        }
    }

    /**
     * Resolves access for 1..100 items in request order (fail-closed on unlicensed paid slots).
     *
     * @param list<EntityAccessRequestItem> $items
     * @return list<EntityAccessDecision>
     */
    #[\NoDiscard]
    public function resolveAccess(array $items, OperationContext $ctx): array
    {
        return $this->resolveAccessInternal($items, $ctx, allowBadgeOnly: false);
    }

    /**
     * @param list<EntityAccessRequestItem> $items
     * @return list<EntityAccessDecision>
     */
    private function resolveAccessInternal(array $items, OperationContext $ctx, bool $allowBadgeOnly): array
    {
        self::assertBatchSize(count($items));
        $this->admitInbound($ctx);

        $visibleTypes = $this->types->findVisible(
            array_map(static fn (EntityAccessRequestItem $item): string => $item->type->value, $items),
            $ctx->activeCompanyId?->value,
        );

        $decisions = [];
        foreach ($this->groupByAdapter($items, $ctx, $allowBadgeOnly, $visibleTypes) as [$adapter, $group]) {
            $resolved = $adapter === null ? [] : $adapter->resolveAccess(array_values($group), $ctx);
            foreach ($group as $urn => $item) {
                $registered = $visibleTypes[$item->type->value] ?? null;
                $badgeOnly = $allowBadgeOnly
                    && $registered instanceof RegisteredEntityType
                    && $registered->lacksLicensedSlot($ctx->licensedAppSlots);
                $decisions[$urn] = $this->normalize($item, $resolved[$urn] ?? null, $badgeOnly);
            }
        }

        $ordered = [];
        foreach ($items as $item) {
            $urn = (new EntityRef($item->type, $item->id))->toUrn();
            $ordered[] = $decisions[$urn] ?? EntityAccessDecision::hidden($item->type, $item->id);
        }

        return $ordered;
    }

    /**
     * Existence probe restricted to system integrity / 152-FZ erasure workers (`company_mode = system`).
     *
     * @param list<EntityRef> $refs
     * @return list<array{type: string, id: string, exists: bool}>
     */
    #[\NoDiscard]
    public function exists(array $refs, OperationContext $ctx): array
    {
        self::assertBatchSize(count($refs));
        $this->admitInbound($ctx);
        if ($ctx->companyMode !== 'system') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entities.exists_batch_forbidden',
                detail: 'exists_batch is reserved for system integrity and erasure workers.',
            );
        }

        $byAdapter = [];
        foreach ($refs as $ref) {
            $adapter = $this->adapters()->adapterFor($ref->type);
            $key = $adapter === null ? '' : (string) spl_object_id($adapter);
            $byAdapter[$key]['adapter'] = $adapter;
            $byAdapter[$key]['refs'][$ref->toUrn()] = $ref;
        }
        $found = [];
        foreach ($byAdapter as $bucket) {
            $adapter = $bucket['adapter'];
            if ($adapter !== null) {
                $found += $adapter->exists(array_values($bucket['refs']), $ctx);
            }
        }

        $results = [];
        foreach ($refs as $ref) {
            $results[] = [
                'type' => $ref->type->value,
                'id' => $ref->id->value,
                'exists' => ($found[$ref->toUrn()] ?? false) === true,
            ];
        }

        return $results;
    }

    /**
     * FLS preview cards: hidden items stay hidden, visible items of a vertical whose paid slot is not licensed are
     * returned as a RedactedEntityBadge (when the actor holds `plan:base`) instead of failing with 403.
     *
     * @param list<EntityRef> $refs
     * @return list<array{ref: EntityRef, visible: bool, summary: ?EntitySummaryItem}>
     */
    #[\NoDiscard]
    public function summaries(array $refs, OperationContext $ctx): array
    {
        $items = array_map(static fn (EntityRef $ref): EntityAccessRequestItem => new EntityAccessRequestItem($ref->type, $ref->id), $refs);
        $decisions = $this->resolveAccessInternal($items, $ctx, allowBadgeOnly: true);

        $needsTypes = false;
        foreach ($decisions as $decision) {
            if ($decision->visible) {
                $needsTypes = true;
                break;
            }
        }
        $visibleTypes = $needsTypes
            ? $this->types->findVisible(
                array_map(static fn (EntityRef $ref): string => $ref->type->value, $refs),
                $ctx->activeCompanyId?->value,
            )
            : [];

        $visibleByAdapter = [];
        $redacted = [];
        foreach ($refs as $index => $ref) {
            $decision = $decisions[$index];
            if (! $decision->visible) {
                continue;
            }
            $type = $visibleTypes[$ref->type->value] ?? null;
            if ($type !== null && $type->requiredAppSlot !== null && $type->lacksLicensedSlot($ctx->licensedAppSlots)) {
                $redacted[$ref->toUrn()] = $type;
                continue;
            }
            $adapter = $this->adapters()->adapterFor($ref->type);
            if ($adapter !== null) {
                $key = (string) spl_object_id($adapter);
                $visibleByAdapter[$key]['adapter'] = $adapter;
                $visibleByAdapter[$key]['refs'][$ref->toUrn()] = $ref;
            }
        }

        $cards = [];
        foreach ($visibleByAdapter as $bucket) {
            $cards += $bucket['adapter']->summaries(array_values($bucket['refs']), $ctx);
        }

        $results = [];
        foreach ($refs as $index => $ref) {
            $urn = $ref->toUrn();
            $decision = $decisions[$index];
            if (isset($redacted[$urn])) {
                $results[] = [
                    'ref' => $ref,
                    'visible' => true,
                    'summary' => self::redactedBadge($ref, $redacted[$urn], $decision),
                ];
                continue;
            }
            $card = $cards[$urn] ?? null;
            if (! $decision->visible || ! $card instanceof EntitySummaryItem || ! $card->ref->equals($ref)) {
                $results[] = ['ref' => $ref, 'visible' => false, 'summary' => null];
                continue;
            }
            $results[] = ['ref' => $ref, 'visible' => true, 'summary' => $card];
        }

        return $results;
    }

    /**
     * Canonical anti-oracle wire payload of a decision (hidden payloads are identical for "absent" and "foreign").
     *
     * @return array{type: string, id: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string, principal_group_urn: ?string}
     */
    #[\NoDiscard]
    public static function decisionPayload(EntityAccessDecision $decision): array
    {
        if (! $decision->visible) {
            return [
                'type' => $decision->type->value,
                'id' => $decision->id->value,
                'visible' => false,
                'allowed_actions' => [],
                'acl_version' => null,
                'lifecycle_state' => null,
                'principal_group_urn' => null,
            ];
        }

        return [
            'type' => $decision->type->value,
            'id' => $decision->id->value,
            'visible' => true,
            'allowed_actions' => $decision->allowedActions,
            'acl_version' => $decision->aclVersion,
            'lifecycle_state' => $decision->lifecycleState,
            'principal_group_urn' => $decision->principalGroupUrn,
        ];
    }

    /**
     * @param list<EntityAccessRequestItem> $items
     * @param array<string, RegisteredEntityType> $visibleTypes
     * @return list<array{0: ?EntityAccessAdapter, 1: array<string, EntityAccessRequestItem>}>
     */
    private function groupByAdapter(array $items, OperationContext $ctx, bool $allowBadgeOnly, array $visibleTypes): array
    {
        $buckets = [];
        foreach ($items as $item) {
            $urn = (new EntityRef($item->type, $item->id))->toUrn();
            $registered = $visibleTypes[$item->type->value] ?? null;
            $adapter = $this->eligible($ctx, $allowBadgeOnly, $registered) ? $this->adapters()->adapterFor($item->type) : null;
            $key = $adapter === null ? '' : (string) spl_object_id($adapter);
            $buckets[$key][0] = $adapter;
            $buckets[$key][1][$urn] = $item;
        }

        return array_values($buckets);
    }

    /**
     * Fail-closed eligibility: an active role is mandatory and the type must be registered for the active company.
     * A type gated by an unlicensed paid slot stays eligible only for `get_summary_batch` (`$allowBadgeOnly = true`)
     * when the actor holds `plan:base` (badge redaction); `resolveAccess()` remains strictly fail-closed.
     */
    private function eligible(OperationContext $ctx, bool $allowBadgeOnly, ?RegisteredEntityType $registered): bool
    {
        if ($ctx->activeRoleId === null) {
            return false;
        }
        if (! $registered instanceof RegisteredEntityType) {
            return false;
        }
        if ($registered->lacksLicensedSlot($ctx->licensedAppSlots)) {
            return $allowBadgeOnly && $ctx->hasLicensedAppSlot(self::BASE_PLAN_SLOT);
        }

        return true;
    }

    /**
     * Visible record of a vertical whose paid slot is not licensed: the actor may only see a redacted badge.
     */
    #[\NoDiscard]
    public function isBadgeOnly(EntityTypeKey $type, OperationContext $ctx): bool
    {
        $registered = $this->types->find($type->value, $ctx->activeCompanyId?->value);

        return $registered instanceof RegisteredEntityType && $registered->lacksLicensedSlot($ctx->licensedAppSlots);
    }

    private function normalize(EntityAccessRequestItem $item, ?EntityAccessDecision $decision, bool $badgeOnly = false): EntityAccessDecision
    {
        if ($decision === null || ! $decision->visible
            || ! $decision->type->equals($item->type) || ! $decision->id->equals($item->id)) {
            return EntityAccessDecision::hidden($item->type, $item->id);
        }
        if ($item->minAclVersion !== null && ($decision->aclVersion === null || $decision->aclVersion < $item->minAclVersion)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entities.acl_version_behind',
                detail: 'The authority has not yet observed the requested ACL version; retry.',
                retryable: true,
                retryAfterSeconds: 1,
            );
        }
        if ($badgeOnly) {
            return new EntityAccessDecision(
                type: $decision->type,
                id: $decision->id,
                visible: true,
                allowedActions: [],
                aclVersion: $decision->aclVersion,
                lifecycleState: null,
                principalGroupUrn: null,
            );
        }

        return $decision;
    }

    private static function redactedBadge(EntityRef $ref, RegisteredEntityType $type, EntityAccessDecision $decision): EntitySummaryItem
    {
        return new EntitySummaryItem(
            ref: $ref,
            title: $type->displayName,
            subtitle: null,
            statusBadge: null,
            updatedAtIso: '1970-01-01T00:00:00Z',
            aclVersion: $decision->aclVersion ?? 0,
            redactedBadge: true,
        );
    }

    private function adapters(): EntityAccessAdapterRegistry
    {
        return $this->adapters ?? $this->types;
    }

    private static function deadlineExhausted(int $remainingMs, int $requiredMs): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Timeout,
            errorCode: 'entities.deadline_budget_exhausted',
            detail: sprintf('Insufficient Wire deadline budget: %d ms remaining, %d ms required.', $remainingMs, $requiredMs),
            context: ['remaining_ms' => $remainingMs, 'required_ms' => $requiredMs],
            retryable: true,
            httpStatusOverride: 504,
        );
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
            httpStatusOverride: 400,
        );
    }
}
