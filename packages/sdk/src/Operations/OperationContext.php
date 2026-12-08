<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Operations;

use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * Immutable verified execution context injected into every `*Action::execute()` and `*Query::execute()`.
 *
 * Boundary fields (account, company, actor, role, scope, slots, epochs) are resolved by the host
 * from verified identity proof and NEVER from user payloads (`S11`). Time is never read here:
 * callers pass the current monotonic clock reading explicitly (`S03`).
 */
final readonly class OperationContext
{
    public const array CHANNELS = ['rest', 'wire', 'mcp', 'in_process'];

    private const string COMPANY_MODE_PATTERN = '/^[a-z][a-z_]{0,31}$/D';

    private const string IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:\-]{1,255}$/D';

    private const string TRACEPARENT_PATTERN = '/^00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/D';

    /**
     * Canonically sorted, de-duplicated visible company identifiers.
     *
     * @var list<string>
     */
    public array $visibleCompanyIds;

    /**
     * Canonically sorted, de-duplicated verified `(plan|app|addon|pack):<slug>` slots of the actor.
     *
     * @var list<string>
     */
    public array $licensedAppSlots;

    /**
     * @param list<string> $visibleCompanyIds
     * @param list<string> $licensedAppSlots
     *
     * @throws InvalidArgumentException when any boundary field is malformed (fail closed)
     */
    public function __construct(
        public UuidV7 $accountId,
        public ?UuidV7 $activeCompanyId,
        public string $companyMode,
        array $visibleCompanyIds,
        public UuidV7 $actorUserId,
        public ?UuidV7 $activeRoleId,
        public ?string $orgScopeLtree,
        array $licensedAppSlots,
        public int $policyEpoch,
        public UuidV7 $operationId,
        public ?string $idempotencyKey,
        public string $traceparent,
        public int $deadlineMonotonicNs,
        public string $channel,
        public ?string $callerCell = null,
    ) {
        if (preg_match(self::COMPANY_MODE_PATTERN, $companyMode) !== 1) {
            throw new InvalidArgumentException('OperationContext companyMode must be a lowercase snake_case token.');
        }

        $this->visibleCompanyIds = self::canonicalList($visibleCompanyIds, 'visibleCompanyIds');

        if ($activeCompanyId !== null && ! in_array($activeCompanyId->value, $this->visibleCompanyIds, true)) {
            throw new InvalidArgumentException('OperationContext activeCompanyId must be one of visibleCompanyIds.');
        }

        if ($orgScopeLtree !== null) {
            self::assertOrgScopeLtree($orgScopeLtree);
        }

        $slots = self::canonicalList($licensedAppSlots, 'licensedAppSlots');
        foreach ($slots as $slot) {
            if (preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $slot) !== 1) {
                throw new InvalidArgumentException('OperationContext licensedAppSlots must match (plan|app|addon|pack):<slug>.');
            }
        }
        $this->licensedAppSlots = $slots;

        if ($policyEpoch < 0) {
            throw new InvalidArgumentException('OperationContext policyEpoch must be >= 0.');
        }

        if ($idempotencyKey !== null && !self::isValidIdempotencyKey($idempotencyKey)) {
            throw new InvalidArgumentException('OperationContext idempotencyKey must be 1..255 URL-safe characters.');
        }

        if (preg_match(self::TRACEPARENT_PATTERN, $traceparent) !== 1) {
            throw new InvalidArgumentException('OperationContext traceparent must be a valid W3C version-00 traceparent.');
        }

        if ($deadlineMonotonicNs <= 0) {
            throw new InvalidArgumentException('OperationContext deadlineMonotonicNs must be a positive monotonic reading.');
        }

        if (! in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('OperationContext channel must be one of rest|wire|mcp|in_process.');
        }

        if ($callerCell !== null && ! in_array($callerCell, ExposeWire::ALLOWED_CALLER_CELLS, true)) {
            throw new InvalidArgumentException('OperationContext callerCell must be a canonical cell.');
        }

        if ($channel === 'wire' && $callerCell === null) {
            throw new InvalidArgumentException('OperationContext on the wire channel requires a verified callerCell.');
        }
    }

    #[\NoDiscard]
    public function hasLicensedAppSlot(string $slot): bool
    {
        return in_array($slot, $this->licensedAppSlots, true);
    }

    public static function isValidIdempotencyKey(string $key): bool
    {
        return preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) === 1;
    }

    /**
     * Remaining deadline budget in whole milliseconds, floored at zero.
     *
     * @throws InvalidArgumentException when the monotonic reading is negative
     */
    #[\NoDiscard]
    public function remainingBudgetMs(int $nowMonotonicNs): int
    {
        self::assertMonotonicReading($nowMonotonicNs);

        $remainingNs = $this->deadlineMonotonicNs - $nowMonotonicNs;

        return $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
    }

    /**
     * @throws InvalidArgumentException when the monotonic reading is negative
     */
    #[\NoDiscard]
    public function isExpired(int $nowMonotonicNs): bool
    {
        self::assertMonotonicReading($nowMonotonicNs);

        return $nowMonotonicNs >= $this->deadlineMonotonicNs;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private static function canonicalList(array $values, string $field): array
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('OperationContext %s must be a list.', $field));
        }

        $strings = [];
        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('OperationContext %s must contain only non-empty strings.', $field));
            }
            $strings[$value] = $value;
        }

        $canonical = array_values($strings);
        sort($canonical, SORT_STRING);

        return $canonical;
    }

    private static function assertMonotonicReading(int $nowMonotonicNs): void
    {
        if ($nowMonotonicNs < 0) {
            throw new InvalidArgumentException('Monotonic clock reading must be >= 0.');
        }
    }

    /**
     * Product ltree limits match LtreePathCodec (label <= 255, depth <= 64).
     * The byte cap runs first so an unbounded path is rejected before decode explodes it.
     */
    private static function assertOrgScopeLtree(string $orgScopeLtree): void
    {
        $maxBytes = LtreePathCodec::DEFAULT_MAX_DEPTH * LtreePathCodec::MAX_LABEL_LENGTH
            + LtreePathCodec::DEFAULT_MAX_DEPTH - 1;
        if (strlen($orgScopeLtree) > $maxBytes) {
            throw new InvalidArgumentException('OperationContext orgScopeLtree must be a valid ltree path.');
        }

        try {
            LtreePathCodec::validatePath($orgScopeLtree);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('OperationContext orgScopeLtree must be a valid ltree path.', 0, $error);
        }
    }
}
