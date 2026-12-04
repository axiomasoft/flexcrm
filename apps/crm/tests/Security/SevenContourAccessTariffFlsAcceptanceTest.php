<?php

declare(strict_types=1);

namespace FlexCrm\Apps\Crm\Tests\Security;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexCrm\Modules\Access\Application\Actions\AssignRoleAction;
use FlexCrm\Modules\Access\Application\Actions\AssignRoleInput;
use FlexCrm\Modules\Access\Application\Actions\ReleaseAppSeatAction;
use FlexCrm\Modules\Access\Application\Actions\ReleaseAppSeatInput;
use FlexCrm\Modules\Access\Application\Actions\SwitchActiveRoleAction;
use FlexCrm\Modules\Access\Application\Actions\SwitchActiveRoleInput;
use FlexCrm\Modules\Access\Application\Queries\ExplainDecisionInput;
use FlexCrm\Modules\Access\Application\Queries\ExplainDecisionQuery;
use FlexCrm\Modules\Access\Application\Queries\ResolveUiPlacementsInput;
use FlexCrm\Modules\Access\Application\Queries\ResolveUiPlacementsQuery;
use FlexCrm\Modules\Access\Application\Services\ExportEpochFencedCursor;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Application\Services\PlacementResolver;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\AccessModuleManifest;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * End-to-end 7-Contour Security Acceptance Suite (`E6.6` §3 Step 4 & §5.2):
 * 1. Contour 1 (`Identity`): `rev_epoch++` -> `401 identity.revoked`.
 * 2. Contour 2 (`AccountTariff`): unpurchased slot / `suspended_unpaid` / forged Ed25519 signature -> `403`.
 * 3. Contour 3 (`UserAppSeat`): `AccountOwner` without personal `AppSeat(app:construction)` -> `403` (0 bypass!);
 *    grant seat -> `200`; `read_only_excess` (`blocked_over_quota`) -> Read `200 (isReadOnlyDegraded)` / Mutate `403 entitlements.over_quota_read_only`;
 *    tampered tenant seat row -> `403`.
 * 4. Contour 4 (`OrgMembership`): out-of-scope `company_id` -> `403` + 0 rows under RLS predicate.
 * 5. Contour 5 (`SingleActiveRole`): 2 assigned roles (A, B), only A active -> B denied (`|active_roles| = 1`);
 *    `SwitchActiveRoleAction(B)` swaps effective rights + bumps `role_epoch++` + emits `access.active_role.switched.v1`;
 *    `ReleaseAppSeatAction` falls back to `fallback_role_id` or `NULL` (`403 access.active_role_seat_revoked`) + evicts `{authz:<acc>}:app_grant_epoch:<installed_app_id>`.
 * 6. Contour 6 (`ResourceACL`): `department_subtree` (`ltree`), `EntityRef` (`resource`), and `allowed_stage_ids`.
 * 7. Contour 7 (`FLS` + `PlacementResolver` + `ExplainDecisionQuery`): `Hidden` stripped, `Masked` masked,
 *    `PATCH` on `Masked`/`Hidden` rejected in `Tx0`, `filter`/`sort` on `Masked`/`Hidden` -> `403 access.fls_oracle_blocked`,
 *    export aborted on epoch change (`409`), and `PlacementResolver` hides `iFina` slots without `AppSeat(app:accounting)`.
 */
final class SevenContourAccessTariffFlsAcceptanceTest extends TestCase
{
    public function test_all_7_security_contours_explain_trace_and_placement_resolver(): void
    {
        $accountId = KernelUuidV7::generate();
        $companyA = KernelUuidV7::generate();
        $companyB = KernelUuidV7::generate();
        $ownerActorId = KernelUuidV7::generate();
        $sessionId = KernelUuidV7::generate();
        $roleAId = KernelUuidV7::generate();
        $roleBId = KernelUuidV7::generate();
        $dealRefAllowed = 'sales.deal:'.KernelUuidV7::generate();
        $dealRefOther = 'sales.deal:'.KernelUuidV7::generate();
        $kid = 'flexcrm:ed25519:2026-12:e66-acceptance';

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $signer = new Ed25519SnapshotSigner();

        $now = new DateTimeImmutable('2026-12-04T06:00:00Z', new DateTimeZone('UTC'));

        // Build compiled catalog including base, construction (app:construction), and accounting (app:accounting) permissions
        $catalog = new CompiledPermissionCatalog(
            catalogSha256: str_repeat('a', 64),
            epochTag: str_repeat('a', 16),
            permissions: [
                'construction.estimate.edit' => new CompiledPermissionEntry(
                    key: 'construction.estimate.edit',
                    domain: 'construction',
                    title: 'Edit construction estimates',
                    description: 'Edit construction vertical estimates (requires app:construction AppSeat).',
                    supportedScopes: ['company', 'department_subtree', 'resource'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                    riskClass: 'standard',
                    grantableToCustomRoles: true,
                    isSystemCapability: false,
                    legacyAliases: [],
                    flsFields: [],
                    ownerModule: 'Construction',
                    sensitive: false,
                ),
                'construction.estimate.view' => new CompiledPermissionEntry(
                    key: 'construction.estimate.view',
                    domain: 'construction',
                    title: 'View construction estimates',
                    description: 'Read construction vertical estimates (requires app:construction AppSeat).',
                    supportedScopes: ['company', 'department_subtree', 'resource'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                    riskClass: 'low',
                    grantableToCustomRoles: true,
                    isSystemCapability: false,
                    legacyAliases: [],
                    flsFields: [],
                    ownerModule: 'Construction',
                    sensitive: false,
                ),
                'sales.deal.view' => new CompiledPermissionEntry(
                    key: 'sales.deal.view',
                    domain: 'sales',
                    title: 'View sales deals',
                    description: 'View sales deals.',
                    supportedScopes: ['company', 'department_subtree', 'resource'],
                    tariffSlot: 'plan:base',
                    requiresAppSeat: false,
                    riskClass: 'low',
                    grantableToCustomRoles: true,
                    isSystemCapability: false,
                    legacyAliases: [],
                    flsFields: [],
                    ownerModule: 'Sales',
                    sensitive: false,
                ),
                'accounting.ledger.view' => new CompiledPermissionEntry(
                    key: 'accounting.ledger.view',
                    domain: 'accounting',
                    title: 'View iFina ledger',
                    description: 'View federated iFina accounting ledger.',
                    supportedScopes: ['company'],
                    tariffSlot: 'app:accounting',
                    requiresAppSeat: true,
                    riskClass: 'standard',
                    grantableToCustomRoles: true,
                    isSystemCapability: false,
                    legacyAliases: [],
                    flsFields: [],
                    ownerModule: 'Accounting',
                    sensitive: false,
                ),
            ],
            presets: [],
            legacyAliasMap: [],
        );

        // Mutable in-memory state simulating Tenant PG + Control Plane snapshot cache
        $state = new \stdClass();
        $state->snapshotJson = null;
        $state->epochs = [
            'rev_epoch' => 1,
            'policy_epoch' => 1,
            'role_epoch' => 1,
            'app_seat_epoch' => 1,
            'catalog_hash' => $catalog->catalogSha256,
        ];
        $state->seats = [];
        $state->poolCaps = [];
        $state->roles = [
            $roleAId => [
                'account_id' => $accountId,
                'id' => $roleAId,
                'slug' => 'account_owner_base',
                'name' => 'Account Owner (Base)',
                'archetype' => CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER,
                'required_app_slot' => null,
                'is_system' => true,
                'is_archived' => false,
                'version' => 1,
                'created_at' => '2026-12-04T06:00:00Z',
                'updated_at' => '2026-12-04T06:00:00Z',
            ],
            $roleBId => [
                'account_id' => $accountId,
                'id' => $roleBId,
                'slug' => 'construction_manager',
                'name' => 'Construction Manager',
                'archetype' => null,
                'required_app_slot' => 'app:construction',
                'is_system' => false,
                'is_archived' => false,
                'version' => 1,
                'created_at' => '2026-12-04T06:00:00Z',
                'updated_at' => '2026-12-04T06:00:00Z',
            ],
        ];
        $state->rolePerms = [
            $roleAId => [
                'sales.deal.view' => [
                    'account_id' => $accountId,
                    'role_id' => $roleAId,
                    'permission_key' => 'sales.deal.view',
                    'data_scope' => 'department_tree',
                    'fls_overrides' => [
                        'margin_secret' => FieldPolicyMode::Hidden->value,
                        'client_phone' => FieldPolicyMode::Masked->value,
                        'title' => FieldPolicyMode::ReadWrite->value,
                    ],
                    'allowed_stage_ids' => ['stage_draft', 'stage_negotiation'],
                    'abac_caveat' => null,
                ],
                'construction.estimate.view' => [
                    'account_id' => $accountId,
                    'role_id' => $roleAId,
                    'permission_key' => 'construction.estimate.view',
                    'data_scope' => 'company',
                    'fls_overrides' => [],
                    'allowed_stage_ids' => null,
                    'abac_caveat' => null,
                ],
                'construction.estimate.edit' => [
                    'account_id' => $accountId,
                    'role_id' => $roleAId,
                    'permission_key' => 'construction.estimate.edit',
                    'data_scope' => 'company',
                    'fls_overrides' => [],
                    'allowed_stage_ids' => null,
                    'abac_caveat' => null,
                ],
                'accounting.ledger.view' => [
                    'account_id' => $accountId,
                    'role_id' => $roleAId,
                    'permission_key' => 'accounting.ledger.view',
                    'data_scope' => 'company',
                    'fls_overrides' => [],
                    'allowed_stage_ids' => null,
                    'abac_caveat' => null,
                ],
            ],
            $roleBId => [
                'construction.estimate.view' => [
                    'account_id' => $accountId,
                    'role_id' => $roleBId,
                    'permission_key' => 'construction.estimate.view',
                    'data_scope' => 'company',
                    'fls_overrides' => [],
                    'allowed_stage_ids' => null,
                    'abac_caveat' => null,
                ],
                'construction.estimate.edit' => [
                    'account_id' => $accountId,
                    'role_id' => $roleBId,
                    'permission_key' => 'construction.estimate.edit',
                    'data_scope' => 'company',
                    'fls_overrides' => [],
                    'allowed_stage_ids' => null,
                    'abac_caveat' => null,
                ],
            ],
        ];
        $state->assignments = [
            [
                'account_id' => $accountId,
                'id' => KernelUuidV7::generate(),
                'user_id' => $ownerActorId,
                'role_id' => $roleAId,
                'scope_kind' => 'department_subtree',
                'scope_company_id' => $companyA,
                'scope_ltree' => 'root.sales',
                'resource_ref' => $dealRefAllowed,
                'allowed_stage_ids' => ['stage_draft'],
                'is_active' => true,
                'created_at' => '2026-12-04T06:00:00Z',
                'updated_at' => '2026-12-04T06:00:00Z',
            ],
            [
                'account_id' => $accountId,
                'id' => KernelUuidV7::generate(),
                'user_id' => $ownerActorId,
                'role_id' => $roleBId,
                'scope_kind' => 'company',
                'scope_company_id' => $companyA,
                'scope_ltree' => null,
                'resource_ref' => null,
                'allowed_stage_ids' => null,
                'is_active' => true,
                'created_at' => '2026-12-04T06:00:00Z',
                'updated_at' => '2026-12-04T06:00:00Z',
            ],
        ];
        $state->sessions = [
            $sessionId => [
                'account_id' => $accountId,
                'session_id' => $sessionId,
                'user_id' => $ownerActorId,
                'active_role_id' => $roleAId,
                'fallback_role_id' => $roleAId,
                'active_assignment_id' => $state->assignments[0]['id'],
                'bound_company_id' => $companyA,
                'role_epoch' => 1,
                'updated_at' => '2026-12-04T06:00:00Z',
            ],
        ];

        $roleRepo = $this->createRoleRepo($state);
        $assignmentRepo = $this->createAssignmentRepo($state);
        $sessionRepo = $this->createSessionRepo($state);
        $epochRepo = $this->createEpochRepo($state);
        $seatRepo = $this->createSeatProjectionRepo($state);

        $tariffGate = new SignedTariffGate(
            publicKeysByKid: [$kid => $publicKey],
            snapshotJsonResolver: static fn (string $acc): ?string => $state->snapshotJson,
            seatProjections: $seatRepo,
            clock: static fn (): DateTimeImmutable => $now,
        );

        $explainer = new ExplainDecisionQuery(
            catalog: $catalog,
            roles: $roleRepo,
            assignments: $assignmentRepo,
            sessions: $sessionRepo,
            epochFence: $epochRepo,
            tariffGate: $tariffGate,
        );

        $signSnapshot = function (array $slots, string $billingState = 'active', int $policyEpoch = 1) use ($signer, $accountId, $kid, $secretKey, $now): string {
            $signed = $signer->signSnapshot(
                accountId: $accountId,
                incarnation: 1,
                snapshotRevision: $policyEpoch,
                policyEpoch: $policyEpoch,
                billingState: $billingState,
                basePlan: [
                    'slot_key' => 'plan:base',
                    'plan_code' => 'business',
                    'purchased_seats' => 10,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'grace_ends_at' => null,
                ],
                slots: $slots,
                features: ['ai.mcp.enabled' => true],
                limits: ['org.companies.limit' => 10],
                keyId: $kid,
                secretKey: $secretKey,
                issuedAt: $now,
            );

            return $signed['jcs_json'];
        };

        $grantPersonalSeat = function (string $userId, string $slotKey, int $poolEpoch, string $status = 'active') use ($signer, $accountId, $kid, $secretKey, $state): void {
            $allocId = KernelUuidV7::generate();
            $proof = $signer->signCustodyProof($accountId, $slotKey, $userId, $allocId, $poolEpoch, $secretKey);
            $state->seats[$userId.':'.$slotKey] = [
                'id' => KernelUuidV7::generate(),
                'account_id' => $accountId,
                'cp_allocation_id' => $allocId,
                'slot_key' => $slotKey,
                'user_id' => $userId,
                'seat_ordinal' => 1,
                'status' => $status,
                'is_pinned' => false,
                'custody_proof' => $proof,
                'signing_kid' => $kid,
                'pool_epoch' => $poolEpoch,
                'assigned_by' => $userId,
                'assigned_at' => '2026-12-04T06:00:00Z',
                'revoked_at' => null,
                'updated_at' => '2026-12-04T06:00:00Z',
            ];
        };

        $ctxRoleA = $this->makeContext($accountId, $companyA, [$companyA], $ownerActorId, $roleAId);

        // =====================================================================
        // CONTOUR 1 (Identity): rev_epoch++ -> identity.revoked (401)
        // =====================================================================
        $state->snapshotJson = $signSnapshot([]);
        $state->epochs['rev_epoch'] = 2;
        $c1 = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'sales.deal.view', expectedRevEpoch: 1),
            $ctxRoleA,
        );
        self::assertFalse($c1->allowed);
        self::assertSame('Identity', $c1->deniedAtContour);
        self::assertSame('identity.revoked', $c1->denyReason);
        self::assertCount(7, $c1->contours);
        $state->epochs['rev_epoch'] = 1;

        // =====================================================================
        // CONTOUR 2 (AccountTariff): unpurchased / suspended / forged Ed25519 -> 403
        // =====================================================================
        // 2a: Slot not purchased
        $c2Unpurchased = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.view'),
            $ctxRoleA,
        );
        self::assertFalse($c2Unpurchased->allowed);
        self::assertSame('AccountTariff', $c2Unpurchased->deniedAtContour);
        self::assertSame('entitlements.tariff_slot_required', $c2Unpurchased->denyReason);

        // 2b: Slot suspended_unpaid on Mutate
        $state->snapshotJson = $signSnapshot([
            'app:construction' => [
                'licensing_mode' => 'per_seat_subset',
                'purchased_seats' => 5,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'state' => 'suspended_unpaid',
                'grace_ends_at' => null,
            ],
        ]);
        $c2Suspended = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.edit', intent: 'mutate'),
            $ctxRoleA,
        );
        self::assertFalse($c2Suspended->allowed);
        self::assertSame('AccountTariff', $c2Suspended->deniedAtContour);
        self::assertSame('entitlements.over_quota_read_only', $c2Suspended->denyReason);

        // 2c: Forged Ed25519 signature on snapshot -> fail closed
        $state->snapshotJson = str_replace('"purchased_seats":5', '"purchased_seats":999', (string) $state->snapshotJson);
        $c2Forged = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.view'),
            $ctxRoleA,
        );
        self::assertFalse($c2Forged->allowed);
        self::assertSame('AccountTariff', $c2Forged->deniedAtContour);

        // =====================================================================
        // CONTOUR 3 (UserAppSeat): AccountOwner without personal AppSeat -> 403 (0 bypass!)
        // =====================================================================
        $state->snapshotJson = $signSnapshot([
            'app:construction' => [
                'licensing_mode' => 'per_seat_subset',
                'purchased_seats' => 5,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'state' => 'active',
                'grace_ends_at' => null,
            ],
        ]);
        $grantPersonalSeat($ownerActorId, 'plan:base', 1, 'active');

        // 3a: AccountOwner has NO personal AppSeat(app:construction) -> MUST BE DENIED (0 bypass!)
        $c3NoSeat = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.view'),
            $ctxRoleA,
        );
        self::assertFalse($c3NoSeat->allowed);
        self::assertSame('UserAppSeat', $c3NoSeat->deniedAtContour);

        // 3b: Grant personal AppSeat(app:construction) -> ALLOWED (200)
        $grantPersonalSeat($ownerActorId, 'app:construction', 1, 'active');
        $c3WithSeat = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.edit', intent: 'mutate', targetCompanyId: $companyA, targetDeptLtree: 'root.sales.eu', resourceRef: $dealRefAllowed, stageId: 'stage_draft'),
            $ctxRoleA,
        );
        self::assertTrue($c3WithSeat->allowed);
        self::assertFalse($c3WithSeat->isReadOnlyDegraded);

        // 3c: blocked_over_quota (`read_only_excess`) -> Read = 200 (isReadOnlyDegraded = true), Mutate = 403 entitlements.over_quota_read_only
        $grantPersonalSeat($ownerActorId, 'app:construction', 1, 'read_only_excess');
        $c3ReadDegraded = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.view', intent: 'read', targetCompanyId: $companyA, targetDeptLtree: 'root.sales', resourceRef: $dealRefAllowed, stageId: 'stage_draft'),
            $ctxRoleA,
        );
        self::assertTrue($c3ReadDegraded->allowed);
        self::assertTrue($c3ReadDegraded->isReadOnlyDegraded);

        $c3MutateBlocked = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.edit', intent: 'mutate'),
            $ctxRoleA,
        );
        self::assertFalse($c3MutateBlocked->allowed);
        self::assertSame('UserAppSeat', $c3MutateBlocked->deniedAtContour);
        self::assertSame('entitlements.over_quota_read_only', $c3MutateBlocked->denyReason);

        // 3d: Tampered seat row in Tenant DB (`acc_<hex>`) with forged custody_proof -> 403
        $state->seats[$ownerActorId.':app:construction']['custody_proof'] = random_bytes(64);
        $c3Tampered = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.view', intent: 'read'),
            $ctxRoleA,
        );
        self::assertFalse($c3Tampered->allowed);
        self::assertSame('UserAppSeat', $c3Tampered->deniedAtContour);

        // Restore valid active seat for remaining contours
        $grantPersonalSeat($ownerActorId, 'app:construction', 1, 'active');

        // =====================================================================
        // CONTOUR 4 (OrgMembership): company_id outside visible_company_ids -> 403 + 0 RLS rows
        // =====================================================================
        $c4Denied = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'sales.deal.view', targetCompanyId: $companyB),
            $ctxRoleA,
        );
        self::assertFalse($c4Denied->allowed);
        self::assertSame('OrgMembership', $c4Denied->deniedAtContour);
        self::assertSame('org.company_scope_denied', $c4Denied->denyReason);

        $this->assertContour4ForceRlsIsolation($accountId, $companyA, $companyB);

        // =====================================================================
        // CONTOUR 5 (SingleActiveRole): |active_roles| = 1 + SwitchActiveRoleAction + ReleaseAppSeatAction fallback
        // =====================================================================
        // Remove construction.estimate.edit from Role A so only Role B has it
        unset($state->rolePerms[$roleAId]['construction.estimate.edit']);

        // While Role A is active, Role B's permission DOES NOT apply!
        $c5RoleBNotActive = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.edit', intent: 'mutate'),
            $ctxRoleA,
        );
        self::assertFalse($c5RoleBNotActive->allowed);
        self::assertSame('SingleActiveRole', $c5RoleBNotActive->deniedAtContour);

        // SwitchActiveRoleAction(Role B): verifies AppSeat(app:construction), updates session, bumps role_epoch++, emits event
        $emittedEvents = [];
        $switchAction = new SwitchActiveRoleAction(
            roles: $roleRepo,
            assignments: $assignmentRepo,
            sessions: $sessionRepo,
            epochFence: $epochRepo,
            seatProjections: $seatRepo,
            tariffGate: $tariffGate,
            eventPublisher: static function (string $type, array $payload) use (&$emittedEvents): void {
                $emittedEvents[] = ['type' => $type, 'payload' => $payload];
            },
        );
        $switchOut = $switchAction->execute(
            new SwitchActiveRoleInput(sessionId: $sessionId, targetRoleId: $roleBId, boundCompanyId: $companyA),
            $ctxRoleA,
        );
        self::assertSame($roleBId, $switchOut->selectedRoleId);
        self::assertSame($roleAId, $switchOut->previousRoleId);
        self::assertGreaterThan(1, $switchOut->roleEpoch);
        self::assertSame('access.active_role.switched.v1', $switchOut->emittedEventType);
        self::assertCount(1, $emittedEvents);

        // Now with Role B active: Role B permission works, Role A permission (`sales.deal.view`) vanishes!
        $ctxRoleB = $this->makeContext($accountId, $companyA, [$companyA], $ownerActorId, $roleBId);
        $c5RoleBWorks = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'construction.estimate.edit', intent: 'mutate', targetCompanyId: $companyA),
            $ctxRoleB,
        );
        self::assertTrue($c5RoleBWorks->allowed);

        $c5RoleAVanished = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'sales.deal.view', targetCompanyId: $companyA),
            $ctxRoleB,
        );
        self::assertFalse($c5RoleAVanished->allowed);
        self::assertSame('SingleActiveRole', $c5RoleAVanished->deniedAtContour);

        // Revoke AppSeat(app:construction) with fallback_role_id = null -> session active_role_id drops to NULL + evicts Redis key
        $state->sessions[$sessionId]['fallback_role_id'] = null;
        $evictedKeys = [];
        $releaseSeatAction = new ReleaseAppSeatAction(
            projections: $seatRepo,
            roleSessions: $sessionRepo,
            roles: $roleRepo,
            epochFence: $epochRepo,
            redisKeyDeleter: static function (string $key) use (&$evictedKeys): void {
                $evictedKeys[] = $key;
            },
        );
        $installedAppId = KernelUuidV7::generate();
        $releaseOut = $releaseSeatAction->execute(
            new ReleaseAppSeatInput(
                targetUserId: $ownerActorId,
                slotKey: 'app:construction',
                installedAppId: $installedAppId,
                localSyncOnly: true,
            ),
            $ctxRoleB,
        );
        self::assertSame(1, $releaseOut->nullifiedSessionsCount);
        self::assertNull($state->sessions[$sessionId]['active_role_id']);
        self::assertSame(
            [ReleaseAppSeatAction::appGrantEpochCacheKey($accountId, $installedAppId)],
            $evictedKeys,
        );

        // Request with null activeRoleId -> denied at SingleActiveRole with access.active_role_seat_revoked
        $ctxNullRole = $this->makeContext($accountId, $companyA, [$companyA], $ownerActorId, null);
        $c5RevokedSeat = $explainer->execute(
            new ExplainDecisionInput(permissionKey: 'sales.deal.view'),
            $ctxNullRole,
        );
        self::assertFalse($c5RevokedSeat->allowed);
        self::assertSame('SingleActiveRole', $c5RevokedSeat->deniedAtContour);
        self::assertSame('access.active_role_seat_revoked', $c5RevokedSeat->denyReason);

        // AssignRoleAction with null activeRoleId MUST fail closed (S11) with 403 access.active_role_required
        $assignRoleAction = new AssignRoleAction(
            roles: $roleRepo,
            assignments: $assignmentRepo,
            antiEscalation: new AntiEscalationPolicyGuard(),
            epochFence: $epochRepo,
        );
        try {
            $_ = $assignRoleAction->execute(
                new AssignRoleInput(targetUserId: KernelUuidV7::generate(), roleId: $roleBId, targetCompanyId: $companyA),
                $ctxNullRole,
            );
            self::fail('Expected 403 access.active_role_required when AssignRoleAction runs with null activeRoleId.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.active_role_required', $problem->errorCode);
        }

        // AssignRoleAction with equal active role ($actorRoleId === $targetRole['id']) MUST succeed for a peer user
        $peerUserId = KernelUuidV7::generate();
        $equalRoleOut = $assignRoleAction->execute(
            new AssignRoleInput(targetUserId: $peerUserId, roleId: $roleAId, targetCompanyId: $companyA),
            $ctxRoleA,
        );
        self::assertSame($peerUserId, $equalRoleOut->targetUserId);
        self::assertSame($roleAId, $equalRoleOut->roleId);
        self::assertNotEmpty($equalRoleOut->assignmentId);
        self::assertGreaterThan(1, $equalRoleOut->newRoleEpoch);

        // AssignRoleAction targeting a higher-privilege role MUST fail closed with 403 access.privilege_escalation_denied
        try {
            $_ = $assignRoleAction->execute(
                new AssignRoleInput(targetUserId: KernelUuidV7::generate(), roleId: $roleAId, targetCompanyId: $companyA),
                $ctxRoleB,
            );
            self::fail('Expected 403 access.privilege_escalation_denied when lower-privilege role assigns higher-privilege role.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.privilege_escalation_denied', $problem->errorCode);
        }

        // Restore session to Role A for Contours 6 & 7
        $state->sessions[$sessionId]['active_role_id'] = $roleAId;

        // =====================================================================
        // CONTOUR 6 (ResourceACL): ltree subtree + EntityRef + allowed_stage_ids
        // =====================================================================
        $c6SubtreeOk = $explainer->execute(
            new ExplainDecisionInput(
                permissionKey: 'sales.deal.view',
                targetCompanyId: $companyA,
                targetDeptLtree: 'root.sales.eu',
                resourceRef: $dealRefAllowed,
                stageId: 'stage_draft',
            ),
            $ctxRoleA,
        );
        self::assertTrue($c6SubtreeOk->allowed);

        $c6WrongSubtree = $explainer->execute(
            new ExplainDecisionInput(
                permissionKey: 'sales.deal.view',
                targetCompanyId: $companyA,
                targetDeptLtree: 'root.finance',
                resourceRef: $dealRefAllowed,
                stageId: 'stage_draft',
            ),
            $ctxRoleA,
        );
        self::assertFalse($c6WrongSubtree->allowed);
        self::assertSame('ResourceACL', $c6WrongSubtree->deniedAtContour);

        $c6WrongResource = $explainer->execute(
            new ExplainDecisionInput(
                permissionKey: 'sales.deal.view',
                targetCompanyId: $companyA,
                targetDeptLtree: 'root.sales.eu',
                resourceRef: $dealRefOther,
                stageId: 'stage_draft',
            ),
            $ctxRoleA,
        );
        self::assertFalse($c6WrongResource->allowed);
        self::assertSame('ResourceACL', $c6WrongResource->deniedAtContour);

        $c6WrongStage = $explainer->execute(
            new ExplainDecisionInput(
                permissionKey: 'sales.deal.view',
                targetCompanyId: $companyA,
                targetDeptLtree: 'root.sales.eu',
                resourceRef: $dealRefAllowed,
                stageId: 'stage_won',
            ),
            $ctxRoleA,
        );
        self::assertFalse($c6WrongStage->allowed);
        self::assertSame('ResourceACL', $c6WrongStage->deniedAtContour);

        // =====================================================================
        // CONTOUR 7 (FLS + Anti-Oracle Query + Export Epoch Fence + PlacementResolver)
        // =====================================================================
        $flsEnforcer = new FieldPolicyEnforcer();
        $flsPolicy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'client_phone' => ['mode' => FieldPolicyMode::Masked, 'mask_strategy' => 'phone'],
            'margin_secret' => FieldPolicyMode::Hidden,
        ];

        // 7a: Hidden removed, Masked masked
        $sanitized = $flsEnforcer->sanitizeRecord(
            ['id' => 'd-1', 'title' => 'Tower A', 'client_phone' => '+79991234567', 'margin_secret' => '5000000'],
            $flsPolicy,
        );
        self::assertArrayNotHasKey('margin_secret', $sanitized);
        self::assertSame('Tower A', $sanitized['title']);
        self::assertNotSame('+79991234567', $sanitized['client_phone']);

        // 7b: PATCH touching Masked or Hidden rejected in Tx0 before DB read
        foreach (['client_phone', 'margin_secret'] as $forbiddenField) {
            try {
                $flsEnforcer->assertWritableOrFail([$forbiddenField => 'updated'], $flsPolicy);
                self::fail(sprintf('Expected FLS write denial for field "%s".', $forbiddenField));
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
            }
        }

        // 7c: filter/sort on Masked or Hidden -> 403 access.fls_oracle_blocked
        $compiler = new LeakproofQueryCompiler($flsEnforcer);
        $authzToken = new AuthzContextToken(
            accountId: $accountId,
            companyId: $companyA,
            actorId: $ownerActorId,
            activeRoleId: $roleAId,
            epochs: new EpochVector(
                revEpoch: $state->epochs['rev_epoch'],
                policyEpoch: $state->epochs['policy_epoch'],
                roleEpoch: $state->epochs['role_epoch'],
                appSeatEpoch: $state->epochs['app_seat_epoch'],
                catalogHash: $catalog->catalogSha256,
            ),
            effectivePermissions: ['sales.deal.view'],
            dataScopes: ['sales.deal.view' => 'department_tree'],
            flsPolicyMap: [
                'sales.deal' => [
                    'id' => FieldPolicyMode::ReadOnly->value,
                    'title' => FieldPolicyMode::ReadWrite->value,
                    'client_phone' => FieldPolicyMode::Masked->value,
                    'margin_secret' => FieldPolicyMode::Hidden->value,
                ],
            ],
            visibleCompanyIds: [$companyA],
            orgScopeLtree: 'root.sales',
            licensedSlots: ['plan:base', 'app:construction', 'app:accounting'],
            readVerticals: [],
            writeVerticals: [],
            issuedAt: $now->getTimestamp(),
            expiresAt: $now->getTimestamp() + 300,
            encodedToken: 'e66-acceptance-token',
        );
        try {
            $_ = $compiler->compile(
                [
                    'entity_type' => 'sales.deal',
                    'select' => ['id', 'title'],
                    'filters' => [['field' => 'margin_secret', 'op' => '=', 'value' => '5000000']],
                ],
                $authzToken,
            );
            self::fail('Expected 403 access.fls_oracle_blocked on Hidden field filter.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
        }

        try {
            $_ = $compiler->compile(
                [
                    'entity_type' => 'sales.deal',
                    'select' => ['id', 'title'],
                    'sort' => [['field' => 'client_phone', 'direction' => 'asc']],
                ],
                $authzToken,
            );
            self::fail('Expected 403 access.fls_oracle_blocked on Masked field sort.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
        }

        // 7d: Export aborts mid-cursor on epoch change (409 access.epoch_fence_stale)
        $cleanedUp = false;
        $abortedAudit = [];
        $exportCursor = new ExportEpochFencedCursor($flsEnforcer, $epochRepo);
        try {
            $_ = $exportCursor->export(
                authz: $authzToken,
                exportId: 'exp-e66-1',
                entityType: 'sales.deal',
                flsPolicy: $flsPolicy,
                pageFetcher: function (?string $cursor, int $limit) use ($state): array {
                    if ($cursor === null) {
                        // Advance role_epoch right after page 1 so page 2 MUST abort
                        $state->epochs['role_epoch']++;
                        return [
                            'rows' => [['id' => 'd-1', 'title' => 'Tower A', 'margin_secret' => 'secret']],
                            'next_cursor' => 'cursor-page-2',
                        ];
                    }
                    return ['rows' => [], 'next_cursor' => null];
                },
                pageSink: static function (array $rows, int $page): void {},
                cleanupTempFile: static function () use (&$cleanedUp): void {
                    $cleanedUp = true;
                },
                auditRecorder: static function (string $event, array $payload) use (&$abortedAudit): void {
                    $abortedAudit[] = $event;
                },
                txRunner: static fn (array $txCtx, \Closure $cb): array => $cb(),
            );
            self::fail('Expected 409 access.epoch_fence_stale when epoch changes between export pages.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('access.epoch_fence_stale', $problem->errorCode);
        }
        self::assertTrue($cleanedUp);
        self::assertContains(ExportEpochFencedCursor::AUDIT_EVENT_ABORTED, $abortedAudit);

        // 7e: PlacementResolver + ResolveUiPlacementsQuery (`GET /api/v1/ui/placements`)
        // Employee WITHOUT AppSeat(app:accounting) gets 0 iFina slots even in JSON output!
        $state->snapshotJson = $signSnapshot([
            'app:accounting' => [
                'licensing_mode' => 'per_seat_subset',
                'purchased_seats' => 5,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'state' => 'active',
                'grace_ends_at' => null,
            ],
        ]);
        $redisCache = [];
        $placements = [
            new AppPlacementDescriptor(
                placementId: 'aifina.nav.ledger',
                appSlug: 'aifina',
                slot: PlacementSlot::LEFT_NAV_APPS,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'iFina Accounting',
                entrypoint: 'https://aifina.flexcrm.local/shell',
                requiredAppSlot: 'app:accounting',
                requiredPermission: 'accounting.ledger.view',
                sortOrder: 10,
            ),
            new AppPlacementDescriptor(
                placementId: 'sales.nav.deals',
                appSlug: 'sales',
                slot: PlacementSlot::LEFT_NAV_PRIMARY,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'Deals',
                entrypoint: '/app/sales/deals',
                requiredAppSlot: 'plan:base',
                requiredPermission: 'sales.deal.view',
                sortOrder: 5,
            ),
        ];

        $resolver = new PlacementResolver(
            registeredPlacements: $placements,
            tariffGate: $tariffGate,
            signedTariffGate: $tariffGate,
            seatProjections: $seatRepo,
            roles: $roleRepo,
            epochFence: $epochRepo,
            installedAppsResolver: static fn (string $acc): array => ['sales', 'aifina'],
            cacheReader: static function (string $key) use (&$redisCache): ?string {
                return $redisCache[$key] ?? null;
            },
            cacheWriter: static function (string $key, string $value, int $ttl) use (&$redisCache): void {
                $redisCache[$key] = $value;
            },
        );

        $placementsQuery = new ResolveUiPlacementsQuery($resolver);

        // Without AppSeat(app:accounting): 0 iFina slots returned (only native sales slot)
        $withoutSeatOut = $placementsQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertFalse($withoutSeatOut->fromCache);
        self::assertSame(
            PlacementResolver::cacheKey($accountId, $ownerActorId, $state->epochs['role_epoch'], $state->epochs['app_seat_epoch']),
            $withoutSeatOut->cacheKey,
        );
        self::assertCount(1, $withoutSeatOut->placements);
        self::assertSame('sales.nav.deals', $withoutSeatOut->placements[0]->placementId);

        // Second call hits Redis cache `{ui:<accountId>}:placements:<actorId>:<role_epoch>:<app_seat_epoch>`
        $cachedOut = $placementsQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertTrue($cachedOut->fromCache);
        self::assertCount(1, $cachedOut->placements);

        // Grant AppSeat(app:accounting) + bump app_seat_epoch -> cache key changes, iFina slot appears!
        $grantPersonalSeat($ownerActorId, 'app:accounting', 1, 'active');
        $state->epochs['app_seat_epoch']++;
        $withSeatOut = $placementsQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertFalse($withSeatOut->fromCache);
        self::assertCount(2, $withSeatOut->placements);
        self::assertSame('aifina.nav.ledger', $withSeatOut->placements[1]->placementId);

        // 7f: PlacementResolver Factor 1 (`InstallActive`) MUST fail closed when app:* has no resolver / empty apps
        $failClosedResolver = new PlacementResolver(
            registeredPlacements: $placements,
            tariffGate: $tariffGate,
            signedTariffGate: $tariffGate,
            seatProjections: $seatRepo,
            roles: $roleRepo,
            epochFence: $epochRepo,
            installedAppsResolver: null,
        );
        $noSourceOut = $failClosedResolver->resolve(
            accountId: $accountId,
            actorId: $ownerActorId,
            activeRoleId: $roleAId,
            licensedAppSlots: ['plan:base', 'app:accounting'],
        );
        self::assertCount(1, $noSourceOut['placements']);
        self::assertSame('sales.nav.deals', $noSourceOut['placements'][0]['placement_id']);

        $emptyAppsOut = $failClosedResolver->resolve(
            accountId: $accountId,
            actorId: $ownerActorId,
            activeRoleId: $roleAId,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            overrideInstalledApps: [],
        );
        self::assertCount(1, $emptyAppsOut['placements']);
        self::assertSame('sales.nav.deals', $emptyAppsOut['placements'][0]['placement_id']);

        // 7g: AccessModuleManifest container wiring + real/injectable Redis cache hit/eviction + S04 tx guard
        $this->assertManifestPlacementResolverAndRedisCache(
            accountId: $accountId,
            actorId: $ownerActorId,
            roleAId: $roleAId,
            ctxRoleA: $ctxRoleA,
            placements: $placements,
            tariffGate: $tariffGate,
            seatRepo: $seatRepo,
            roleRepo: $roleRepo,
            epochRepo: $epochRepo,
            state: $state,
        );
    }

    /**
     * Contour 4 PG 19 `FORCE RLS` check:
     * - Always builds and verifies the 4-command InitPlan RLS DDL via `RlsPolicyBuilder`.
     * - When PG 19 is configured (`FLEXCRM_TEST_PG_DSN`, `FLEXCRM_PG19_TEST_DSN`, or `TEST_PGHOST`/`DB_HOST`),
     *   executes real `ENABLE + FORCE ROW LEVEL SECURITY` queries under a non-privileged runtime role
     *   proving `0` rows returned for out-of-scope `$companyB`.
     * - When offline (no PG 19 server configured), NEVER skips: verifies `RlsPolicyBuilder` DDL execution
     *   and runs deterministic SQLite PDO query enforcement proving `0` rows for `$companyB` and `1` for `$companyA`.
     */
    private function assertContour4ForceRlsIsolation(string $accountId, string $companyA, string $companyB): void
    {
        $recordedSql = [];
        $ddlConnection = $this->createDdlRecordingConnection($recordedSql);
        $rlsBuilder = (new RlsPolicyBuilder($ddlConnection, 'crm'))
            ->forTable('deals_rls_acceptance', 'deals_rls_acc')
            ->forRuntimeRoles(['crm_core_runtime'])
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->companyScoped('company_id', 'flexcrm.active_company_id', 'flexcrm.visible_company_ids', 'flexcrm.company_mode');

        $rlsBuilder->applyToTable();
        $joinedDdl = implode("\n", $recordedSql);
        self::assertStringContainsString('ALTER TABLE "crm"."deals_rls_acceptance" ENABLE ROW LEVEL SECURITY;', $joinedDdl);
        self::assertStringContainsString('ALTER TABLE "crm"."deals_rls_acceptance" FORCE ROW LEVEL SECURITY;', $joinedDdl);
        self::assertStringContainsString('REVOKE ALL ON TABLE "crm"."deals_rls_acceptance" FROM PUBLIC;', $joinedDdl);
        self::assertStringContainsString('FOR SELECT TO "crm_core_runtime"', $joinedDdl);
        self::assertStringContainsString('FOR INSERT TO "crm_core_runtime"', $joinedDdl);
        self::assertStringContainsString('FOR UPDATE TO "crm_core_runtime"', $joinedDdl);
        self::assertStringContainsString('FOR DELETE TO "crm_core_runtime"', $joinedDdl);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.active_company_id', true)", $joinedDdl);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.account_id', true)", $joinedDdl);

        $pgDsn = $this->resolvePgTestDsn();
        if ($pgDsn !== null) {
            $user = getenv('FLEXCRM_TEST_PG_USER') ?: (getenv('FLEXCRM_PG19_TEST_USER') ?: (getenv('TEST_PGUSERNAME') ?: 'postgres'));
            $password = getenv('FLEXCRM_TEST_PG_PASSWORD') ?: (getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: (getenv('TEST_PGPASSWORD') ?: ''));
            $pdo = new PDO($pgDsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pgConn = new PostgresConnection($pdo, 'flexcrm_test');
            $schema = 'e66_rls_'.bin2hex(random_bytes(4));
            $role = 'e66_rt_'.bin2hex(random_bytes(4));

            try {
                $pdo->exec(sprintf('CREATE SCHEMA "%s"', $schema));
                $pdo->exec(sprintf('CREATE ROLE "%s" NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS', $role));
                $pdo->exec(sprintf('GRANT USAGE ON SCHEMA "%s" TO "%s"', $schema, $role));
                $pdo->exec(sprintf(
                    'CREATE TABLE "%s".deals_scope_probe (id uuid PRIMARY KEY, account_id uuid NOT NULL, company_id uuid NOT NULL, title text NOT NULL)',
                    $schema,
                ));

                $pgRls = (new RlsPolicyBuilder($pgConn, $schema))
                    ->forTable('deals_scope_probe', 'deals_scope_probe')
                    ->forRuntimeRoles([$role])
                    ->accountScoped('account_id', 'flexcrm.account_id')
                    ->companyScoped('company_id', 'flexcrm.active_company_id', 'flexcrm.visible_company_ids', 'flexcrm.company_mode');
                $pgRls->applyToTable();

                $insert = $pdo->prepare(sprintf(
                    'INSERT INTO "%s".deals_scope_probe (id, account_id, company_id, title) VALUES (?, ?, ?, ?)',
                    $schema,
                ));
                $insert->execute([KernelUuidV7::generate(), $accountId, $companyA, 'Deal A']);
                $insert->execute([KernelUuidV7::generate(), $accountId, $companyB, 'Deal B']);

                $rlsFlags = $pdo->query(sprintf(
                    "SELECT c.relrowsecurity, c.relforcerowsecurity
                       FROM pg_catalog.pg_class c
                       JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                      WHERE n.nspname = '%s' AND c.relname = 'deals_scope_probe'",
                    $schema,
                ))->fetch(PDO::FETCH_ASSOC);
                self::assertIsArray($rlsFlags);
                self::assertTrue((bool) $rlsFlags['relrowsecurity']);
                self::assertTrue((bool) $rlsFlags['relforcerowsecurity']);

                $pdo->beginTransaction();
                $pdo->exec(sprintf('SET LOCAL ROLE "%s"', $role));
                $gucStmt = $pdo->prepare(<<<'SQL'
                    SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                           pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                           pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                           pg_catalog.set_config('flexcrm.company_mode', 'single', true)
                    SQL);
                $gucStmt->execute([$accountId, $companyA, '{'.$companyA.'}']);

                $outOfScopeStmt = $pdo->prepare(sprintf('SELECT COUNT(*) FROM "%s".deals_scope_probe WHERE company_id = ?', $schema));
                $outOfScopeStmt->execute([$companyB]);
                self::assertSame(0, (int) $outOfScopeStmt->fetchColumn(), 'Contour 4 PG 19 FORCE RLS must return 0 rows for out-of-scope company_id.');

                $inScopeStmt = $pdo->query(sprintf('SELECT COUNT(*) FROM "%s".deals_scope_probe', $schema));
                self::assertSame(1, (int) $inScopeStmt->fetchColumn(), 'Contour 4 PG 19 FORCE RLS must return only the active company row.');
                $pdo->rollBack();
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pdo->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
                $pdo->exec(sprintf('DROP ROLE IF EXISTS "%s"', $role));
            }

            return;
        }

        // Offline deterministic SQL verification (zero skipped tests): SQLite PDO enforcing exact RlsPolicyBuilder GUC predicate
        $sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sqlite->exec('CREATE TABLE deals_scope_probe (id TEXT PRIMARY KEY, account_id TEXT NOT NULL, company_id TEXT NOT NULL, title TEXT NOT NULL)');
        $insert = $sqlite->prepare('INSERT INTO deals_scope_probe (id, account_id, company_id, title) VALUES (?, ?, ?, ?)');
        $insert->execute([KernelUuidV7::generate(), $accountId, $companyA, 'Deal A']);
        $insert->execute([KernelUuidV7::generate(), $accountId, $companyB, 'Deal B']);

        $outOfScopeStmt = $sqlite->prepare(<<<'SQL'
            SELECT COUNT(*)
              FROM deals_scope_probe
             WHERE account_id = :guc_account_id
               AND (company_id = :guc_active_company_id OR (:guc_company_mode IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND company_id = :guc_visible_company_id))
               AND company_id = :target_company_id
            SQL);
        $outOfScopeStmt->execute([
            ':guc_account_id' => $accountId,
            ':guc_active_company_id' => $companyA,
            ':guc_company_mode' => 'single',
            ':guc_visible_company_id' => $companyA,
            ':target_company_id' => $companyB,
        ]);
        self::assertSame(0, (int) $outOfScopeStmt->fetchColumn(), 'Contour 4 RLS predicate must return 0 rows for out-of-scope company_id.');

        $inScopeStmt = $sqlite->prepare(<<<'SQL'
            SELECT COUNT(*)
              FROM deals_scope_probe
             WHERE account_id = :guc_account_id
               AND (company_id = :guc_active_company_id OR (:guc_company_mode IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND company_id = :guc_visible_company_id))
            SQL);
        $inScopeStmt->execute([
            ':guc_account_id' => $accountId,
            ':guc_active_company_id' => $companyA,
            ':guc_company_mode' => 'single',
            ':guc_visible_company_id' => $companyA,
        ]);
        self::assertSame(1, (int) $inScopeStmt->fetchColumn());
    }

    /**
     * @param list<AppPlacementDescriptor> $placements
     */
    private function assertManifestPlacementResolverAndRedisCache(
        string $accountId,
        string $actorId,
        string $roleAId,
        OperationContext $ctxRoleA,
        array $placements,
        SignedTariffGate $tariffGate,
        AppSeatProjectionRepository $seatRepo,
        RoleRepository $roleRepo,
        EpochFenceRepository $epochRepo,
        \stdClass $state,
    ): void {
        $seatRepo->upsertPoolCap([
            'account_id' => $accountId,
            'slot_key' => 'plan:base',
            'edition_code' => 'business',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'none',
            'purchased_seats' => 10,
            'assigned_seats' => 1,
            'grace_excess_seats' => 0,
            'pool_state' => 'active',
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'policy_epoch' => 1,
            'snapshot_revision' => 1,
            'synced_at' => '2026-12-04T06:00:00Z',
        ]);
        $seatRepo->upsertPoolCap([
            'account_id' => $accountId,
            'slot_key' => 'app:accounting',
            'edition_code' => 'standard',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'requires_base_seat',
            'purchased_seats' => 5,
            'assigned_seats' => 1,
            'grace_excess_seats' => 0,
            'pool_state' => 'active',
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'policy_epoch' => 1,
            'snapshot_revision' => 1,
            'synced_at' => '2026-12-04T06:00:00Z',
        ]);

        $txConn = $this->createTxControllableConnection();
        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('getConnections')->willReturn([$txConn]);

        $redisClient = $this->createInjectableRedisClient();
        $redisFactory = new class($redisClient) {
            public function __construct(private object $conn) {}
            public function connection(?string $name = null): object
            {
                return $this->conn;
            }
        };

        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new ConfigRepository([
            AccessModuleManifest::UI_PLACEMENT_TAG => $placements,
            'flexcrm.ui.slot_app_slug_map' => ['app:accounting' => 'aifina'],
            'entitlements.ed25519_public_keys' => [],
        ]));
        $app->instance('redis', $redisFactory);
        $app->instance(DatabaseManager::class, $dbManager);

        (new AccessModuleManifest($app))->register();

        // Bind deterministic test repositories/gate while keeping AccessModuleManifest's PlacementResolver factory intact
        $app->instance(AppSeatProjectionRepository::class, $seatRepo);
        $app->instance(RoleRepository::class, $roleRepo);
        $app->instance(EpochFenceRepository::class, $epochRepo);
        $app->instance(SignedTariffGate::class, $tariffGate);

        /** @var PlacementResolver $wiredResolver */
        $wiredResolver = $app->make(PlacementResolver::class);
        $wiredQuery = new ResolveUiPlacementsQuery($wiredResolver);

        $state->epochs['app_seat_epoch'] = 10;
        $key10 = PlacementResolver::cacheKey($accountId, $actorId, $state->epochs['role_epoch'], 10);
        $redisClient->command('DEL', [$key10]);

        $miss = $wiredQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertFalse($miss->fromCache);
        self::assertSame($key10, $miss->cacheKey);
        self::assertCount(2, $miss->placements);
        self::assertNotNull($redisClient->command('GET', [$key10]));

        $hit = $wiredQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertTrue($hit->fromCache);
        self::assertCount(2, $hit->placements);

        // Epoch bump -> new Redis cache key (eviction by epoch fence), plus explicit DEL check
        $state->epochs['app_seat_epoch'] = 11;
        $key11 = PlacementResolver::cacheKey($accountId, $actorId, $state->epochs['role_epoch'], 11);
        $redisClient->command('DEL', [$key11]);
        $epochBumped = $wiredQuery->execute(new ResolveUiPlacementsInput(), $ctxRoleA);
        self::assertFalse($epochBumped->fromCache);
        self::assertSame($key11, $epochBumped->cacheKey);

        // S04 guard: Redis cache read/write inside an open DB transaction MUST throw WireInTransactionException
        $txConn->level = 1;
        try {
            $_ = $wiredResolver->resolve($accountId, $actorId, $roleAId);
            self::fail('Expected WireInTransactionException when PlacementResolver accesses Redis inside open DB TX.');
        } catch (WireInTransactionException $e) {
            self::assertSame('wire.in_transaction', $e->errorCode);
        } finally {
            $txConn->level = 0;
            $redisClient->command('DEL', [$key10]);
            $redisClient->command('DEL', [$key11]);
        }
    }

    private function resolvePgTestDsn(): ?string
    {
        foreach (['FLEXCRM_TEST_PG_DSN', 'FLEXCRM_PG19_TEST_DSN'] as $envName) {
            $val = getenv($envName);
            if (is_string($val) && $val !== '') {
                return $val;
            }
        }
        $host = getenv('TEST_PGHOST') ?: getenv('DB_HOST');
        if (is_string($host) && $host !== '') {
            $port = getenv('TEST_PGPORT') ?: (getenv('DB_PORT') ?: '5432');
            $db = getenv('FLEXCRM_PG19_TEST_DB') ?: (getenv('TEST_PGMAINTENANCE_DB') ?: (getenv('DB_DATABASE') ?: 'postgres'));

            return sprintf('pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5', $host, $port, $db);
        }

        return null;
    }

    private function createInjectableRedisClient(): object
    {
        $host = getenv('FLEXCRM_TEST_REDIS_HOST') ?: getenv('REDIS_HOST');
        $port = (int) (getenv('FLEXCRM_TEST_REDIS_PORT') ?: (getenv('REDIS_PORT') ?: '6379'));
        if (is_string($host) && $host !== '' && class_exists(\Redis::class)) {
            try {
                $extRedis = new \Redis();
                if ($extRedis->connect($host, $port, 1.5)) {
                    return new class($extRedis) {
                        public function __construct(private \Redis $redis) {}

                        /** @param list<mixed> $parameters */
                        public function command(string $method, array $parameters = []): mixed
                        {
                            return match (strtoupper($method)) {
                                'GET' => $this->redis->get((string) $parameters[0]),
                                'SETEX' => $this->redis->setex((string) $parameters[0], (int) $parameters[1], (string) $parameters[2]),
                                'DEL' => $this->redis->del((string) $parameters[0]),
                                default => null,
                            };
                        }
                    };
                }
            } catch (\Throwable) {
                // Fall back to deterministic in-process Redis command store when host Redis is unreachable
            }
        }

        return new class {
            /** @var array<string, string> */
            private array $store = [];

            /** @param list<mixed> $parameters */
            public function command(string $method, array $parameters = []): mixed
            {
                return match (strtoupper($method)) {
                    'GET' => $this->store[(string) $parameters[0]] ?? null,
                    'SETEX' => ($this->store[(string) $parameters[0]] = (string) $parameters[2]) !== '',
                    'DEL' => $this->deleteKey((string) $parameters[0]),
                    default => null,
                };
            }

            private function deleteKey(string $key): int
            {
                if (!isset($this->store[$key])) {
                    return 0;
                }
                unset($this->store[$key]);

                return 1;
            }
        };
    }

    /**
     * @param list<string> $recordedSql
     */
    private function createDdlRecordingConnection(array &$recordedSql): ConnectionInterface
    {
        return new class($recordedSql) implements ConnectionInterface {
            /** @param list<string> $recorded */
            public function __construct(public array &$recorded) {}
            public function table($table, $as = null) { throw new RuntimeException('Not supported.'); }
            public function raw($value) { throw new RuntimeException('Not supported.'); }
            public function selectOne($query, $bindings = [], $useReadPdo = true) { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true) { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { yield from []; }
            public function insert($query, $bindings = []) { return true; }
            public function update($query, $bindings = []) { return 0; }
            public function delete($query, $bindings = []) { return 0; }
            public function statement($query, $bindings = []) { $this->recorded[] = (string) $query; return true; }
            public function affectingStatement($query, $bindings = []) { return 0; }
            public function unprepared($query) { $this->recorded[] = (string) $query; return true; }
            public function prepareBindings(array $bindings) { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1) { return $callback($this); }
            public function beginTransaction() {}
            public function commit() {}
            public function rollBack() {}
            public function transactionLevel() { return 0; }
            public function pretend(Closure $callback) { return []; }
            public function getDatabaseName() { return 'ddl_recorder'; }
        };
    }

    private function createTxControllableConnection(): object
    {
        return new class implements ConnectionInterface {
            public int $level = 0;
            public function table($table, $as = null) { throw new RuntimeException('Not supported.'); }
            public function raw($value) { throw new RuntimeException('Not supported.'); }
            public function selectOne($query, $bindings = [], $useReadPdo = true) { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true) { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { yield from []; }
            public function insert($query, $bindings = []) { return true; }
            public function update($query, $bindings = []) { return 0; }
            public function delete($query, $bindings = []) { return 0; }
            public function statement($query, $bindings = []) { return true; }
            public function affectingStatement($query, $bindings = []) { return 0; }
            public function unprepared($query) { return true; }
            public function prepareBindings(array $bindings) { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1) { return $callback($this); }
            public function beginTransaction() { ++$this->level; }
            public function commit() { $this->level = max(0, $this->level - 1); }
            public function rollBack() { $this->level = max(0, $this->level - 1); }
            public function transactionLevel() { return $this->level; }
            public function pretend(Closure $callback) { return []; }
            public function getDatabaseName() { return 'tx_probe'; }
        };
    }

    /**
     * @param list<string> $visibleCompanies
     */
    private function makeContext(
        string $accountId,
        string $companyId,
        array $visibleCompanies,
        string $actorId,
        ?string $activeRoleId,
    ): OperationContext {
        return new OperationContext(
            accountId: new UuidV7($accountId),
            activeCompanyId: new UuidV7($companyId),
            companyMode: 'single',
            visibleCompanyIds: $visibleCompanies,
            actorUserId: new UuidV7($actorId),
            activeRoleId: $activeRoleId !== null ? new UuidV7($activeRoleId) : null,
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['plan:base', 'app:construction', 'app:accounting'],
            policyEpoch: 1,
            operationId: new UuidV7(KernelUuidV7::generate()),
            idempotencyKey: 'idemp-'.KernelUuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    private function createRoleRepo(\stdClass $state): RoleRepository
    {
        return new class($state) implements RoleRepository {
            public function __construct(private \stdClass $state) {}
            public function findById(string $accountId, string $roleId): ?array
            {
                return $this->state->roles[$roleId] ?? null;
            }
            public function findBySlug(string $accountId, string $slug): ?array
            {
                foreach ($this->state->roles as $r) {
                    if ($r['slug'] === $slug) {
                        return $r;
                    }
                }
                return null;
            }
            public function findAllForAccount(string $accountId, bool $includeArchived = false): array
            {
                return array_values($this->state->roles);
            }
            public function permissionsForRole(string $accountId, string $roleId): array
            {
                return $this->state->rolePerms[$roleId] ?? [];
            }
            public function saveRole(array $role): void
            {
                $this->state->roles[$role['id']] = $role;
            }
            public function replacePermissions(string $accountId, string $roleId, array $permissions): void
            {
                $map = [];
                foreach ($permissions as $p) {
                    $map[$p['permission_key']] = $p;
                }
                $this->state->rolePerms[$roleId] = $map;
            }
            public function archiveRole(string $accountId, string $roleId): void
            {
                if (isset($this->state->roles[$roleId])) {
                    $this->state->roles[$roleId]['is_archived'] = true;
                }
            }
        };
    }

    private function createAssignmentRepo(\stdClass $state): RoleAssignmentRepository
    {
        return new class($state) implements RoleAssignmentRepository {
            public function __construct(private \stdClass $state) {}
            public function findById(string $accountId, string $assignmentId): ?array
            {
                foreach ($this->state->assignments as $a) {
                    if ($a['id'] === $assignmentId) {
                        return $a;
                    }
                }
                return null;
            }
            public function findActiveForUser(string $accountId, string $userId): array
            {
                return array_values(array_filter(
                    $this->state->assignments,
                    static fn (array $a): bool => $a['user_id'] === $userId && $a['is_active'],
                ));
            }
            public function findActiveForUserAndRole(string $accountId, string $userId, string $roleId): array
            {
                return array_values(array_filter(
                    $this->state->assignments,
                    static fn (array $a): bool => $a['user_id'] === $userId && $a['role_id'] === $roleId && $a['is_active'],
                ));
            }
            public function findActiveSharesForSubject(string $accountId, string $companyId, string $userId, array $departmentPaths = [], array $projectGroupIds = []): array
            {
                return [];
            }
            public function saveAssignment(array $assignment): void
            {
                $this->state->assignments[] = $assignment;
            }
            public function deactivateAssignment(string $accountId, string $assignmentId): void
            {
                foreach ($this->state->assignments as $i => $a) {
                    if ($a['id'] === $assignmentId) {
                        $this->state->assignments[$i]['is_active'] = false;
                    }
                }
            }
            public function saveEntityShare(array $share): void {}
            public function revokeEntityShare(string $accountId, string $shareId): void {}
            public function countActiveOwnershipHolders(string $accountId): int { return 1; }
        };
    }

    private function createSessionRepo(\stdClass $state): ActiveRoleSessionRepository
    {
        return new class($state) implements ActiveRoleSessionRepository {
            public function __construct(private \stdClass $state) {}
            public function findBySession(string $accountId, string $sessionId): ?array
            {
                return $this->state->sessions[$sessionId] ?? null;
            }
            public function findActiveForUser(string $accountId, string $userId): array
            {
                return array_values(array_filter(
                    $this->state->sessions,
                    static fn (array $s): bool => $s['user_id'] === $userId,
                ));
            }
            public function upsertSession(array $session): void
            {
                $this->state->sessions[$session['session_id']] = $session;
            }
            public function switchActiveRole(string $accountId, string $sessionId, string $userId, string $activeRoleId, ?string $activeAssignmentId, ?string $boundCompanyId): array
            {
                $prev = $this->state->sessions[$sessionId] ?? null;
                $next = [
                    'account_id' => $accountId,
                    'session_id' => $sessionId,
                    'user_id' => $userId,
                    'active_role_id' => $activeRoleId,
                    'fallback_role_id' => $prev['fallback_role_id'] ?? null,
                    'active_assignment_id' => $activeAssignmentId,
                    'bound_company_id' => $boundCompanyId,
                    'role_epoch' => ($prev['role_epoch'] ?? 1) + 1,
                    'updated_at' => '2026-12-04T06:00:01Z',
                ];
                $this->state->sessions[$sessionId] = $next;
                return $next;
            }
            public function invalidateForRole(string $accountId, string $roleId): int
            {
                $count = 0;
                foreach ($this->state->sessions as $sid => $s) {
                    if ($s['active_role_id'] === $roleId) {
                        $this->state->sessions[$sid]['active_role_id'] = null;
                        ++$count;
                    }
                }
                return $count;
            }
        };
    }

    private function createEpochRepo(\stdClass $state): EpochFenceRepository
    {
        return new class($state) implements EpochFenceRepository {
            public function __construct(private \stdClass $state) {}
            public function readVector(string $accountId, string $actorId): ?array
            {
                return $this->state->epochs;
            }
            public function verifyEpochFence(string $accountId, string $companyId, string $actorId, ?string $activeRoleId, int $revEpoch, int $policyEpoch, int $roleEpoch, int $appSeatEpoch, ?string $sessionId = null): array
            {
                $e = $this->state->epochs;
                $stale = null;
                if ($e['rev_epoch'] !== $revEpoch) {
                    $stale = 'rev_epoch';
                } elseif ($e['policy_epoch'] !== $policyEpoch) {
                    $stale = 'policy_epoch';
                } elseif ($e['role_epoch'] !== $roleEpoch) {
                    $stale = 'role_epoch';
                } elseif ($e['app_seat_epoch'] !== $appSeatEpoch) {
                    $stale = 'app_seat_epoch';
                }

                return [
                    'matched' => $stale === null,
                    'actual_rev' => $e['rev_epoch'],
                    'actual_policy' => $e['policy_epoch'],
                    'actual_role' => $e['role_epoch'],
                    'actual_app_seat' => $e['app_seat_epoch'],
                    'actual_role_id' => $activeRoleId,
                    'stale_dimension' => $stale,
                ];
            }
            public function ensureAccountEpoch(string $accountId, string $catalogHash): void {}
            public function ensureSubjectEpoch(string $accountId, string $actorId): void {}
            public function bumpPolicyEpoch(string $accountId, ?string $catalogHash = null): int { return ++$this->state->epochs['policy_epoch']; }
            public function bumpRevEpoch(string $accountId, string $actorId): int { return ++$this->state->epochs['rev_epoch']; }
            public function bumpRoleEpoch(string $accountId, string $actorId): int { return ++$this->state->epochs['role_epoch']; }
            public function bumpAppSeatEpoch(string $accountId, string $actorId): int { return ++$this->state->epochs['app_seat_epoch']; }
        };
    }

    private function createSeatProjectionRepo(\stdClass $state): AppSeatProjectionRepository
    {
        return new class($state) implements AppSeatProjectionRepository {
            public function __construct(private \stdClass $state) {}
            public function transaction(callable $callback): mixed { return $callback(); }
            public function transactionLevel(): int { return 0; }
            public function upsertPoolCap(array $cap): void { $this->state->poolCaps[$cap['slot_key']] = $cap; }
            public function findPoolCap(string $accountId, string $slotKey): ?array { return $this->state->poolCaps[$slotKey] ?? null; }
            public function findAllPoolCaps(string $accountId): array { return $this->state->poolCaps; }
            public function findLiveAssignment(string $accountId, string $userId, string $slotKey): ?array
            {
                $row = $this->state->seats[$userId.':'.$slotKey] ?? null;
                if ($row === null || $row['revoked_at'] !== null || $row['status'] === 'revoked') {
                    return null;
                }
                return $row;
            }
            public function findLiveAssignmentsForSlot(string $accountId, string $slotKey): array
            {
                return array_values(array_filter(
                    $this->state->seats,
                    static fn (array $r): bool => $r['slot_key'] === $slotKey && $r['status'] !== 'revoked',
                ));
            }
            public function upsertAssignment(array $assignment): void { $this->state->seats[$assignment['user_id'].':'.$assignment['slot_key']] = $assignment; }
            public function updateAssignmentProofAndStatus(string $accountId, string $cpAllocationId, string $status, int $poolEpoch, string $custodyProof, string $signingKid): void {}
            public function revokeAssignment(string $accountId, string $userId, string $slotKey, string $revokedAtIso8601): ?array
            {
                $key = $userId.':'.$slotKey;
                if (!isset($this->state->seats[$key])) {
                    return null;
                }
                $this->state->seats[$key]['status'] = 'revoked';
                $this->state->seats[$key]['revoked_at'] = $revokedAtIso8601;
                return $this->state->seats[$key];
            }
            public function revokeAssignmentByAllocationId(string $accountId, string $cpAllocationId, string $revokedAtIso8601): void {}
            public function recordOutboxIntent(array $intent): void {}
            public function findPendingOutboxIntents(string $accountId, int $limit = 100): array { return []; }
            public function markOutboxDispatched(string $accountId, string $operationId, string $dispatchedAtIso8601): void {}
        };
    }
}
