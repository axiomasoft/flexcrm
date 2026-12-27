<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use Illuminate\Database\ConnectionInterface;
use JsonException;

/**
 * Production `SiblingConnectionStatusContextResolver` (`C74-FIX-BLK-01`).
 *
 * Reads live authorization, entitlement (`TariffGatePort` strictly outside DB transactions per `S04`),
 * personal seat registry (`access.acc_seat_pool_caps` / `access.acc_app_seat_assignments`),
 * and binding owner decision via `SECURITY DEFINER` function `integration.aifina_sibling_connection_status_v1`.
 * Fails closed with zero fabricated seats, entitlements, or owner bypass.
 */
final readonly class RuntimeSiblingConnectionStatusContextResolver implements SiblingConnectionStatusContextResolver
{
    /** @var list<string> */
    private const array ALLOWED_ENVIRONMENTS = ['cloud', 'on_prem', 'staging', 'local'];

    /**
     * @param ?list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds
     * @param array<string, list<string>> $disabledPlacementsByCompany
     */
    public function __construct(
        private ScopedDatabasePort $database,
        private ?TariffGatePort $tariffGate = null,
        private bool $f1ReadOnlyProfile = false,
        private string $adapterVersion = AiFinaFederatedModule::ADAPTER_V1_VERSION,
        private string $uiSchemaVersion = AiFinaFederatedModule::UI_SCHEMA_VERSION,
        private string $transportVersion = AiFinaFederatedModule::TRANSPORT_VERSION,
        private ?array $enabledPlacementCodes = null,
        private array $enabledCompanyIds = [],
        private array $disabledPlacementsByCompany = [],
        private string $environment = 'cloud',
        private ?string $ownerContact = null,
    ) {}

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(
        ScopedDatabasePort $database,
        ?TariffGatePort $tariffGate,
        array $config,
    ): self {
        $enabledPlacementCodes = null;
        if (array_key_exists('enabled_placement_codes', $config) && is_array($config['enabled_placement_codes'])) {
            $enabledPlacementCodes = self::stringList($config['enabled_placement_codes']);
        }

        $disabledByCompany = [];
        if (is_array($config['disabled_placements_by_company'] ?? null)) {
            foreach ($config['disabled_placements_by_company'] as $companyId => $codes) {
                if (is_string($companyId) && trim($companyId) !== '' && is_array($codes)) {
                    $disabledByCompany[trim($companyId)] = self::stringList($codes);
                }
            }
        }

        $env = is_string($config['environment'] ?? null) && in_array(trim($config['environment']), self::ALLOWED_ENVIRONMENTS, true)
            ? trim($config['environment'])
            : 'cloud';

        return new self(
            database: $database,
            tariffGate: $tariffGate,
            f1ReadOnlyProfile: ($config['f1_read_only_profile'] ?? false) === true,
            adapterVersion: self::nonEmptyStringOrDefault($config['adapter_version'] ?? null, AiFinaFederatedModule::ADAPTER_V1_VERSION),
            uiSchemaVersion: self::nonEmptyStringOrDefault($config['ui_schema_version'] ?? null, AiFinaFederatedModule::UI_SCHEMA_VERSION),
            transportVersion: self::nonEmptyStringOrDefault($config['transport_version'] ?? null, AiFinaFederatedModule::TRANSPORT_VERSION),
            enabledPlacementCodes: $enabledPlacementCodes,
            enabledCompanyIds: is_array($config['enabled_company_ids'] ?? null) ? self::stringList($config['enabled_company_ids']) : [],
            disabledPlacementsByCompany: $disabledByCompany,
            environment: $env,
            ownerContact: self::nullableTrimmedString($config['owner_contact'] ?? null),
        );
    }

    public function resolve(AccessProof $proof): ?array
    {
        $accountId = trim($proof->accountId());
        $companyId = trim($proof->companyId());
        $actorId = trim($proof->actorId());
        $roleId = trim($proof->roleId());

        if ($accountId === '' || $companyId === '' || $actorId === '' || $roleId === '') {
            return null;
        }

        // Phase 1 (outside DB tx, S04): resolve live EntitlementSnapshot v2 slots and features fail-closed.
        [$entitledTariffSlots, $entitledFeatures] = $this->resolveEntitlements($accountId);

        // Phase 2 (short scoped DB read tx, S08): verify scope binding and read live seats + owner decision.
        /** @var array<string, mixed>|null $dbState */
        $dbState = $this->database->run(function () use ($accountId, $companyId, $actorId, $roleId): ?array {
            $scope = $this->database->scope();
            if ($scope->accountId !== $accountId || $scope->scopeId !== $companyId) {
                return null;
            }
            if ($scope->actorId !== null && $scope->actorId !== $actorId) {
                return null;
            }
            if ($scope->activeRoleId !== null && $scope->activeRoleId !== $roleId) {
                return null;
            }

            $db = $this->database->connection();
            $seatState = $this->readSeatState($db, $accountId, $actorId);
            $bindingMeta = $this->readBindingOwnerMeta($db, $accountId, $companyId);

            return [
                'active_role_slug' => $scope->activeRoleSlug,
                'seat_state' => $seatState,
                'binding_meta' => $bindingMeta,
            ];
        });

        if ($dbState === null) {
            return null;
        }

        $activeRoleSlug = is_string($dbState['active_role_slug'] ?? null) && $dbState['active_role_slug'] !== ''
            ? $dbState['active_role_slug']
            : null;
        $actorRoles = $activeRoleSlug !== null ? [$activeRoleSlug] : [];
        $isAccountOwner = $activeRoleSlug === 'company_owner';

        /** @var array{assigned_app_slots: list<string>, app_seat_epoch: int, seat_snapshot: ?array<string, mixed>, seat_pool_metadata: array<string, mixed>} $seatState */
        $seatState = $dbState['seat_state'];
        /** @var array{owner_decision: ?array<string, mixed>, environment: string, owner_contact: ?string} $bindingMeta */
        $bindingMeta = $dbState['binding_meta'];

        $activeCapabilities = self::stringList($proof->effectivePermissions());
        $policyEpoch = max(1, $proof->policyEpoch());
        $roleRevision = max(1, $proof->roleRevision());

        $context = new PlacementMatchContext(
            accountId: $accountId,
            actorUserId: $actorId,
            activeCompanyId: $companyId,
            slot: AiFinaFederatedModule::CONNECTION_STATUS_SLOT,
            entityRef: null,
            roleEpoch: $policyEpoch,
            appSeatEpoch: $seatState['app_seat_epoch'],
            activeCapabilities: $activeCapabilities,
            assignedAppSlots: $seatState['assigned_app_slots'],
            entitledTariffSlots: $entitledTariffSlots,
            entitledFeatures: $entitledFeatures,
            isAccountOwner: $isAccountOwner,
            fieldPolicy: null,
            rawSduiPayloadsByCode: null,
        );

        return [
            'context' => $context,
            'actor_roles' => $actorRoles,
            'seat_snapshot' => $seatState['seat_snapshot'],
            'seat_pool_metadata' => $seatState['seat_pool_metadata'],
            'owner_decision' => $bindingMeta['owner_decision'],
            'permissions_version' => sprintf('rv_%d', $roleRevision),
            'f1_read_only_profile' => $this->f1ReadOnlyProfile,
            'adapter_version' => $this->adapterVersion,
            'ui_schema_version' => $this->uiSchemaVersion,
            'transport_version' => $this->transportVersion,
            'enabled_placement_codes' => $this->enabledPlacementCodes ?? [AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE],
            'enabled_company_ids' => $this->enabledCompanyIds,
            'disabled_placements_by_company' => $this->disabledPlacementsByCompany,
            'environment' => $bindingMeta['environment'],
            'owner_contact' => $bindingMeta['owner_contact'],
        ];
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function resolveEntitlements(string $accountId): array
    {
        if ($this->tariffGate === null) {
            return [[], []];
        }

        $slots = [];
        $features = [];

        try {
            $this->tariffGate->withinRequest(static function (TariffGatePort $scopedGate) use ($accountId, &$slots, &$features): void {
                if ($scopedGate->hasFeature($accountId, AiFinaFederatedModule::TARIFF_SLOT, false)) {
                    $slots[] = AiFinaFederatedModule::TARIFF_SLOT;
                }
                if ($scopedGate->hasFeature($accountId, AiFinaFederatedModule::MIN_TARIFF_FEATURE, false)) {
                    $features[] = AiFinaFederatedModule::MIN_TARIFF_FEATURE;
                }
            });
        } catch (\Throwable) {
            // Fail closed: never fabricate entitlements when TariffGatePort is unavailable or rejects.
            return [[], []];
        }

        return [$slots, $features];
    }

    /**
     * @return array{
     *   assigned_app_slots: list<string>,
     *   app_seat_epoch: int,
     *   seat_snapshot: ?array<string, mixed>,
     *   seat_pool_metadata: array<string, mixed>
     * }
     */
    private function readSeatState(ConnectionInterface $db, string $accountId, string $actorId): array
    {
        $poolRow = $db->selectOne(<<<'SQL'
            SELECT slot_key, pool_state, purchased_seats, assigned_seats,
                   grace_excess_seats, grace_ends_at, pool_epoch
              FROM access.acc_seat_pool_caps
             WHERE account_id = ? AND slot_key = ?
             LIMIT 1
            SQL, [$accountId, AiFinaFederatedModule::TARIFF_SLOT]);

        $assignmentRow = $db->selectOne(<<<'SQL'
            SELECT status, pool_epoch, cp_allocation_id
              FROM access.acc_app_seat_assignments
             WHERE account_id = ?
               AND user_id = ?
               AND slot_key = ?
               AND status IN ('active', 'read_only_excess')
             LIMIT 1
            SQL, [$accountId, $actorId, AiFinaFederatedModule::TARIFF_SLOT]);

        $pool = is_object($poolRow) ? (array) $poolRow : (is_array($poolRow) ? $poolRow : null);
        $assignment = is_object($assignmentRow) ? (array) $assignmentRow : (is_array($assignmentRow) ? $assignmentRow : null);

        if ($pool === null) {
            return [
                'assigned_app_slots' => [],
                'app_seat_epoch' => 1,
                'seat_snapshot' => null,
                'seat_pool_metadata' => [
                    'status' => 'unknown',
                    'assignedSeatPresent' => false,
                    'poolConsistent' => null,
                ],
            ];
        }

        $purchasedSeats = (int) ($pool['purchased_seats'] ?? 0);
        $assignedSeats = (int) ($pool['assigned_seats'] ?? 0);
        $graceExcessSeats = (int) ($pool['grace_excess_seats'] ?? 0);
        $poolState = is_string($pool['pool_state'] ?? null) ? trim($pool['pool_state']) : 'unknown';
        $poolEpoch = max(1, (int) ($pool['pool_epoch'] ?? 1));
        $poolConsistent = $assignedSeats >= 0
            && $purchasedSeats >= 0
            && $graceExcessSeats >= 0
            && $assignedSeats <= ($purchasedSeats + $graceExcessSeats)
            && $poolState !== 'suspended_unpaid';

        $hasAssignment = $assignment !== null;
        $assignmentStatus = $hasAssignment && is_string($assignment['status'] ?? null) ? trim($assignment['status']) : null;
        $assignmentEpoch = $hasAssignment ? max(1, (int) ($assignment['pool_epoch'] ?? 1)) : 1;
        $ownerMatches = $hasAssignment && $assignmentEpoch <= $poolEpoch;

        // Zero owner bypass: only an active personal assignment inside a consistent active/grace pool grants the slot.
        $grantSlot = $hasAssignment
            && $assignmentStatus === 'active'
            && $poolConsistent
            && in_array($poolState, ['active', 'grace_over_quota'], true);

        $snapshotStatus = match (true) {
            ! $poolConsistent => 'inconsistent',
            $grantSlot => 'active',
            $hasAssignment => 'warning',
            default => 'no_seat_assigned',
        };

        $poolMetadataStatus = match (true) {
            ! $poolConsistent => 'inconsistent',
            $grantSlot => 'ready',
            default => 'no_seat_assigned',
        };

        $poolId = is_string($pool['slot_key'] ?? null) && trim($pool['slot_key']) !== ''
            ? trim($pool['slot_key'])
            : AiFinaFederatedModule::TARIFF_SLOT;

        $expiresAt = is_string($pool['grace_ends_at'] ?? null) && trim($pool['grace_ends_at']) !== ''
            ? trim($pool['grace_ends_at'])
            : null;

        return [
            'assigned_app_slots' => $grantSlot ? [AiFinaFederatedModule::TARIFF_SLOT] : [],
            'app_seat_epoch' => $poolEpoch,
            'seat_snapshot' => [
                'status' => $snapshotStatus,
                'pool_id' => $poolId,
                'owner_matches' => $hasAssignment ? $ownerMatches : null,
                'consistent' => $poolConsistent,
                'active_count' => $assignedSeats,
                'expires_at' => $expiresAt,
            ],
            'seat_pool_metadata' => [
                'status' => $poolMetadataStatus,
                'assignedSeatPresent' => $grantSlot,
                'poolConsistent' => $poolConsistent,
            ],
        ];
    }

    /**
     * Reads binding owner-decision metadata exclusively through the `SECURITY DEFINER`
     * projection function (`integration.aifina_sibling_connection_status_v1`) so runtime
     * roles never need direct grants on `integration.sibling_connection_bindings`.
     *
     * @return array{
     *   owner_decision: ?array<string, mixed>,
     *   environment: string,
     *   owner_contact: ?string
     * }
     */
    private function readBindingOwnerMeta(ConnectionInterface $db, string $accountId, string $companyId): array
    {
        $row = $db->selectOne(
            'SELECT integration.aifina_sibling_connection_status_v1(?::uuid, ?::uuid) AS snapshot',
            [$accountId, $companyId],
        );

        $raw = is_object($row) ? ($row->snapshot ?? null) : (is_array($row) ? ($row['snapshot'] ?? null) : null);
        $decoded = null;
        if (is_string($raw)) {
            try {
                $parsed = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                $decoded = is_array($parsed) ? $parsed : null;
            } catch (JsonException) {
                $decoded = null;
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }

        $bindings = is_array($decoded['pair_bindings'] ?? null)
            ? array_values(array_filter($decoded['pair_bindings'], is_array(...)))
            : [];

        if (count($bindings) !== 1) {
            return [
                'owner_decision' => null,
                'environment' => $this->environment,
                'owner_contact' => $this->ownerContact,
            ];
        }

        $single = $bindings[0];
        $environment = is_string($single['environment'] ?? null) && in_array(trim($single['environment']), self::ALLOWED_ENVIRONMENTS, true)
            ? trim($single['environment'])
            : $this->environment;
        $ownerContact = self::nullableTrimmedString($single['owner_contact'] ?? null) ?? $this->ownerContact;
        $decidedAt = self::nullableTrimmedString($single['owner_decided_at'] ?? null);
        $confirmed = ($single['owner_decision_confirmed'] ?? false) === true && $decidedAt !== null;

        return [
            'owner_decision' => [
                'status' => $confirmed ? 'confirmed' : 'pending',
                'ownerContact' => $ownerContact,
                'decidedAtUtc' => $decidedAt,
            ],
            'environment' => $environment,
            'owner_contact' => $ownerContact,
        ];
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (is_string($v) && trim($v) !== '') {
                $out[] = trim($v);
            }
        }

        return array_values(array_unique($out));
    }

    private static function nonEmptyStringOrDefault(mixed $value, string $default): string
    {
        return self::nullableTrimmedString($value) ?? $default;
    }

    private static function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
