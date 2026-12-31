<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Services\OverQuotaGraceTransitionService;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Domain\Entities\SeatAllocation;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusInput;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Templates\SchemaDigestCalculator;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaExportPort;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\LegacyAiFinaExportFacade;
use FlexCrm\Sdk\FederatedModuleContract;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use Generator;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates E11.3 production simulation presets (`base_per_seat`, `aifina_federated`, `enterprise_full`),
 * combining live `ProvisionSimRunner` / `ProvisionSimVerifier` (V1-V8) with deterministic
 * cryptographic, seat-custody, iFina N-1/MCP, and 4-contour FLS verification.
 */
final readonly class ProvisionSimulator
{
    private const string SNAPSHOT_KEY_ID = 'flexcrm:ed25519:2026-12:provision-sim';

    /**
     * @param  (Closure(string, ?string): array<string, mixed>)|null  $liveRunner
     * @param  (Closure(string): array<string, mixed>)|null  $liveVerifier
     */
    public function __construct(
        private string $rootPath,
        private PresetRegistry $registry,
        private ?Closure $liveRunner = null,
        private ?Closure $liveVerifier = null,
    ) {
        if ($this->rootPath === '' || !is_dir($this->rootPath)) {
            throw new InvalidArgumentException(sprintf('Invalid rootPath "%s".', $this->rootPath));
        }
    }

    /**
     * Runs simulation for one preset or `'all'` production presets.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function simulate(string $presetSelection = 'all', ?string $profile = null, bool $requireLiveDb = true): array
    {
        $resolvedProfile = $this->registry->profile($profile);
        $presetNames = $presetSelection === 'all'
            ? PresetRegistry::PRODUCTION_PRESET_NAMES
            : [$presetSelection];

        $hasLiveEnv = $this->hasLiveControlPlaneEnv();
        if ($requireLiveDb && !$hasLiveEnv && $this->liveRunner === null) {
            throw new RuntimeException(
                'Live PostgreSQL control plane environment (DB_HOST / FLEXCRM_DB_CONTROL_HOST) is required for live V1-V8 provisioning.',
            );
        }

        $runner = $this->liveRunner ?? function (string $name, ?string $prof): array {
            return (new ProvisionSimRunner($this->rootPath, $this->registry))->run($name, $prof);
        };
        $verifier = $this->liveVerifier ?? function (string $accountId): array {
            return (new ProvisionSimVerifier($this->rootPath))->verify($accountId);
        };

        $presetResults = [];
        $allPassed = true;

        foreach ($presetNames as $name) {
            $preset = $this->registry->get($name, $resolvedProfile);
            $domainResult = $this->verifyPresetDomainContracts($name, $preset);

            $v1V8Passed = false;
            $accountsVerified = [];
            if ($hasLiveEnv || $this->liveRunner !== null) {
                $runResult = $runner($name, $resolvedProfile);
                if (($runResult['ok'] ?? false) !== true) {
                    throw new RuntimeException(sprintf('ProvisionSimRunner failed for preset "%s".', $name));
                }
                $accountIds = array_values((array) ($runResult['account_ids'] ?? []));
                if ($accountIds === []) {
                    throw new RuntimeException(sprintf('ProvisionSimRunner returned zero account_ids for preset "%s".', $name));
                }
                $v1V8Passed = true;
                foreach ($accountIds as $accountId) {
                    $verified = $verifier((string) $accountId);
                    $accountsVerified[] = $verified;
                    if (($verified['ok'] ?? false) !== true) {
                        $v1V8Passed = false;
                    }
                }
            }

            $presetPassed = ($domainResult['passed'] === true) && (!$requireLiveDb || $v1V8Passed);
            if (!$presetPassed) {
                $allPassed = false;
            }

            $presetResults[$name] = $domainResult + [
                'v1_v8_passed' => $v1V8Passed,
                'accounts_verified' => $accountsVerified,
                'passed' => $presetPassed,
            ];
        }

        return [
            'ok' => $allPassed,
            'passed' => $allPassed,
            'preset' => $presetSelection,
            'profile' => $resolvedProfile,
            'mode' => $requireLiveDb ? 'live_pg19' : 'offline_contract',
            'presets' => $presetResults,
        ];
    }

    /**
     * Runs deterministic cryptographic, seat-custody, iFina N-1/MCP, and FLS verification
     * without requiring a live PostgreSQL control-plane database.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function evaluatePresetContracts(string $presetSelection = 'all', ?string $profile = null): array
    {
        return $this->simulate($presetSelection, $profile, requireLiveDb: false);
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return array<string, mixed>
     */
    private function verifyPresetDomainContracts(string $name, array $preset): array
    {
        return match ($name) {
            'base_per_seat' => $this->verifyBasePerSeat($preset),
            'aifina_federated' => $this->verifyAifinaFederated($preset),
            'enterprise_full' => $this->verifyEnterpriseFull($preset),
            default => $this->verifyGenericSnapshot($preset),
        };
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return array<string, mixed>
     */
    private function verifyBasePerSeat(array $preset): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner(new JcsCanonicalizer());
        $accountId = UuidV7::generate();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        [$poolRepo, $allocRepo] = $this->makeInMemorySeatRepositories();
        $basePoolId = UuidV7::generate();
        $constrPoolId = UuidV7::generate();
        $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');

        $poolRepo->upsertPool([
            'id' => $basePoolId,
            'account_id' => $accountId,
            'trf_space_id' => null,
            'slot_key' => 'plan:base',
            'edition_code' => 'base',
            'licensing_mode' => 'per_seat',
            'seat_dependency' => 'none',
            'purchased_seats' => 10,
            'min_committed_seats' => 1,
            'assigned_seats' => 0,
            'grace_excess_seats' => 0,
            'pool_state' => AccountSeatPool::STATE_ACTIVE,
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'updated_at' => $nowIso,
        ]);
        $poolRepo->upsertPool([
            'id' => $constrPoolId,
            'account_id' => $accountId,
            'trf_space_id' => null,
            'slot_key' => 'app:construction',
            'edition_code' => 'standard',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'requires_base_seat',
            'purchased_seats' => 3,
            'min_committed_seats' => 0,
            'assigned_seats' => 0,
            'grace_excess_seats' => 0,
            'pool_state' => AccountSeatPool::STATE_ACTIVE,
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'updated_at' => $nowIso,
        ]);

        $allocator = new ControlPlaneSeatAllocator(
            pools: $poolRepo,
            allocations: $allocRepo,
            signer: $signer,
            signingKid: self::SNAPSHOT_KEY_ID,
            secretKeyProvider: static fn (): string => $secretKey,
            clock: static fn (): DateTimeImmutable => $now,
        );
        $graceService = new OverQuotaGraceTransitionService(
            pools: $poolRepo,
            allocations: $allocRepo,
            signer: $signer,
            signingKid: self::SNAPSHOT_KEY_ID,
            secretKeyProvider: static fn (): string => $secretKey,
            clock: static fn (): DateTimeImmutable => $now,
        );

        // 1. Saturate plan:base 10/10
        $users = [];
        for ($i = 1; $i <= 11; ++$i) {
            $users[$i] = UuidV7::generate();
        }
        $actorId = $users[1];

        $allocByUser = [];
        for ($i = 1; $i <= 10; ++$i) {
            $res = $allocator->assignBaseSeat($accountId, $users[$i], $actorId, 'sim-base-'.$i);
            $_confirmed = $allocator->confirmSeatLease($accountId, $res['allocation']['id']);
            $allocByUser[$i] = $res['allocation'];
        }
        $saturatedPool = $poolRepo->findPool($accountId, 'plan:base');
        $custodyVerified = $saturatedPool !== null
            && $saturatedPool['assigned_seats'] === 10
            && $signer->verifyCustodyProof(
                $accountId,
                'plan:base',
                $users[1],
                $allocByUser[1]['id'],
                $saturatedPool['pool_epoch'],
                $allocRepo->findLiveByPoolAndUser($basePoolId, $users[1])['custody_proof'] ?? '',
                $publicKey,
            );

        // 2. Negative: 11th seat oversell at 10/10 MUST fail with 402 entitlements.seat_pool_exhausted
        $oversellRejected402 = false;
        try {
            $_oversell = $allocator->assignBaseSeat($accountId, $users[11], $actorId, 'sim-base-oversell-11');
        } catch (DomainProblem $problem) {
            $oversellRejected402 = $problem->httpStatus() === 402
                && $problem->errorCode === 'entitlements.seat_pool_exhausted';
        }

        // 3. No company_owner bypass without app:construction seat
        $baseSigned = $this->signPoolSnapshot($signer, $accountId, $poolRepo, $secretKey, 1, $now);
        $snapshotBytes = $baseSigned['size_bytes'];
        if ($snapshotBytes >= Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES) {
            throw new RuntimeException(sprintf('EntitlementSnapshot v2 exceeded 16 KiB (%d bytes).', $snapshotBytes));
        }

        $ownerBypassGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $baseSigned['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot, int $_epoch): ?array => $this->readInMemorySeat($allocRepo, $acc, $uid, $slot),
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );
        $ownerBypassBlocked = false;
        try {
            $_unexpected = $ownerBypassGate->requireAppSeat($accountId, $users[1], 'app:construction', SignedTariffGate::INTENT_READ);
        } catch (DomainProblem $problem) {
            $ownerBypassBlocked = $problem->httpStatus() === 403
                && in_array($problem->errorCode, ['entitlements.app_seat_required', 'access.app_seat_required'], true);
        }

        // 4. Atomic transferAppSeat at 10/10: user10 -> user11, preserves ordinal 10, bumps epoch, invalidates user10's old proof
        $staleUser10Row = $allocRepo->findLiveByPoolAndUser($basePoolId, $users[10]);
        $transferRes = $allocator->transferAppSeat($accountId, $users[10], $users[11], 'plan:base', $actorId, 'sim-transfer-10-11');
        $_confirmedTransfer = $allocator->confirmSeatLease($accountId, $transferRes['allocation']['id']);
        $postTransferSnapshot = $this->signPoolSnapshot($signer, $accountId, $poolRepo, $secretKey, 2, $now);

        $transferGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $postTransferSnapshot['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot, int $_epoch): ?array => $this->readInMemorySeat($allocRepo, $acc, $uid, $slot),
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );
        $transferDecision = $transferGate->requireAppSeat($accountId, $users[11], 'plan:base', SignedTariffGate::INTENT_MUTATE);
        $transferPassed = $transferRes['transferred_ordinal'] === 10
            && $transferRes['pool']['assigned_seats'] === 10
            && $transferDecision['allowed'] === true
            && $transferDecision['seat_ordinal'] === 10
            && $transferDecision['pool_epoch'] === $transferRes['pool']['pool_epoch'];

        // Stale epoch proof held by user10 (pool_epoch from before transfer) MUST be rejected by SignedTariffGate!
        $staleEpochGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $postTransferSnapshot['jcs_json'],
            seatCacheReader: static function (string $acc, string $uid, string $slot, int $_epoch) use ($staleUser10Row, $accountId): ?array {
                if ($staleUser10Row === null) {
                    return null;
                }

                return [
                    'id' => $staleUser10Row['id'],
                    'account_id' => $accountId,
                    'cp_allocation_id' => $staleUser10Row['id'],
                    'slot_key' => 'plan:base',
                    'user_id' => $uid,
                    'seat_ordinal' => $staleUser10Row['seat_ordinal'],
                    'status' => 'active',
                    'is_pinned' => $staleUser10Row['is_pinned'],
                    'custody_proof' => $staleUser10Row['custody_proof'],
                    'signing_kid' => $staleUser10Row['signing_kid'],
                    'pool_epoch' => $staleUser10Row['pool_epoch'],
                    'assigned_by' => $staleUser10Row['assigned_by'],
                    'assigned_at' => $staleUser10Row['created_at'],
                    'revoked_at' => null,
                    'updated_at' => $staleUser10Row['updated_at'],
                ];
            },
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );
        $staleEpochRejected = false;
        try {
            $_stale = $staleEpochGate->requireAppSeat($accountId, $users[10], 'plan:base', SignedTariffGate::INTENT_READ);
        } catch (DomainProblem $problem) {
            $staleEpochRejected = $problem->httpStatus() === 403
                && $problem->errorCode === 'entitlements.invalid_custody_proof';
        }

        // 5. Downgrade app:construction 3 -> 1: 14-day grace_over_quota -> Day 14 is_pinned DESC, seat_ordinal ASC enforcement
        $c1 = $allocator->assignAppSeat($accountId, $users[1], 'app:construction', $actorId, 'sim-c1');
        $_cc1 = $allocator->confirmSeatLease($accountId, $c1['allocation']['id']);
        $c2 = $allocator->assignAppSeat($accountId, $users[2], 'app:construction', $actorId, 'sim-c2');
        $_cc2 = $allocator->confirmSeatLease($accountId, $c2['allocation']['id']);
        $c3 = $allocator->assignAppSeat($accountId, $users[3], 'app:construction', $actorId, 'sim-c3');
        $_cc3 = $allocator->confirmSeatLease($accountId, $c3['allocation']['id']);

        // Pin ordinal #3 (user3) so is_pinned DESC, seat_ordinal ASC keeps user3 active and degrades user1 & user2
        $_pinned = $allocator->pinSeat($accountId, $c3['allocation']['id'], true);

        $graceResult = $graceService->applyPurchasedSeatsChange($accountId, 'app:construction', 1, $now);
        $grace14dOk = $graceResult['pool']['pool_state'] === AccountSeatPool::STATE_GRACE_OVER_QUOTA
            && $graceResult['pool']['grace_excess_seats'] === 2
            && $graceResult['pool']['grace_ends_at'] === $now->modify('+14 days')->format('Y-m-d\TH:i:s\Z');

        // During grace (Day 7), user1 & user3 remain fully writable
        $day7 = $now->modify('+7 days');
        $duringGraceSnapshot = $this->signPoolSnapshot($signer, $accountId, $poolRepo, $secretKey, 3, $day7);
        $duringGraceGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $duringGraceSnapshot['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot, int $_epoch): ?array => $this->readInMemorySeat($allocRepo, $acc, $uid, $slot),
            clock: static fn (): DateTimeImmutable => $day7->modify('+10 seconds'),
        );
        $duringGraceWrite = $duringGraceGate->requireAppSeat($accountId, $users[1], 'app:construction', SignedTariffGate::INTENT_MUTATE);
        $grace14dOk = $grace14dOk && $duringGraceWrite['allowed'] === true && $duringGraceWrite['is_read_only_degraded'] === false;

        // Day 14 expiration: enforceExpiredGraceForPool keeps user3 (pinned) active, marks user1 & user2 read_only_excess
        $day14 = $now->modify('+14 days +1 second');
        $enforced = $graceService->enforceExpiredGraceForPool($accountId, 'app:construction', $day14);
        $pinnedPriorityOk = $enforced['transitioned'] === true
            && count($enforced['kept_active']) === 1
            && $enforced['kept_active'][0]['user_id'] === $users[3]
            && count($enforced['read_only_excess']) === 2;

        $postDay14Snapshot = $this->signPoolSnapshot($signer, $accountId, $poolRepo, $secretKey, 4, $day14);
        $downgradeGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $postDay14Snapshot['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot, int $_epoch): ?array => $this->readInMemorySeat($allocRepo, $acc, $uid, $slot),
            clock: static fn (): DateTimeImmutable => $day14->modify('+10 seconds'),
        );
        $activeWrite = $downgradeGate->requireAppSeat($accountId, $users[3], 'app:construction', SignedTariffGate::INTENT_MUTATE);
        $excessRead = $downgradeGate->requireAppSeat($accountId, $users[1], 'app:construction', SignedTariffGate::INTENT_READ);
        $excessMutateBlocked = false;
        try {
            $_blocked = $downgradeGate->requireAppSeat($accountId, $users[1], 'app:construction', SignedTariffGate::INTENT_MUTATE);
        } catch (DomainProblem $problem) {
            $excessMutateBlocked = $problem->httpStatus() === 403 && $problem->errorCode === 'entitlements.over_quota_read_only';
        }

        $gracePassed = $grace14dOk
            && $pinnedPriorityOk
            && $activeWrite['allowed'] === true
            && $activeWrite['is_read_only_degraded'] === false
            && $excessRead['allowed'] === true
            && $excessRead['is_read_only_degraded'] === true
            && $excessMutateBlocked;

        $passed = $custodyVerified
            && $oversellRejected402
            && $ownerBypassBlocked
            && $transferPassed
            && $staleEpochRejected
            && $gracePassed;

        return [
            'passed' => $passed,
            'snapshot_bytes' => $snapshotBytes,
            'custody_proof_verified' => $custodyVerified,
            'oversell_11th_rejected_402' => $oversellRejected402,
            'owner_bypass_blocked' => $ownerBypassBlocked,
            'transfer_10_of_10_passed' => $transferPassed,
            'stale_epoch_proof_rejected' => $staleEpochRejected,
            'grace_14d_verified' => $grace14dOk,
            'pinned_priority_selected' => $pinnedPriorityOk,
            'grace_to_excess_readonly_passed' => $gracePassed,
            'seat_table' => $preset['seat_storage']['tenant_assignments_table'] ?? 'access.acc_app_seat_assignments',
        ];
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return array<string, mixed>
     */
    private function verifyAifinaFederated(array $preset): array
    {
        $compiler = new ManifestCompiler();
        $module = new AiFinaFederatedModule();
        $manifestJson = (string) file_get_contents($module->manifestPath());
        $schemaPath = dirname(__DIR__, 3).'/contracts/_shared/app-manifest.v2.schema.json';
        $schemaJson = (string) file_get_contents($schemaPath);
        $validatedManifest = $compiler->validateAppManifestV2($manifestJson, $schemaJson);
        $rawManifest = $module->readManifestJson();

        $externalDbIsolated = ($validatedManifest['database'] ?? null) === null
            && ($validatedManifest['php_entrypoints'] ?? null) === null
            && ($validatedManifest['slug'] ?? '') === 'aifina'
            && ($validatedManifest['trust_tier'] ?? '') === 'first_party_sibling'
            && ($validatedManifest['tariff_slot'] ?? '') === 'app:accounting';

        $contractsOk = interface_exists(FederatedModuleContract::class)
            && class_exists(AiFinaExportPort::class)
            && interface_exists(AiFinaExporter::class)
            && interface_exists('FlexCrm\\Modules\\Billing\\Contracts\\AiFinaExportPort');

        $hasSiblingShellPlacement = false;
        foreach ($module->placements() as $placement) {
            if ($placement->surfaceMode === PlacementSurfaceMode::FEDERATED_SIBLING_SHELL
                && $placement->requiredAppSlot === 'app:accounting') {
                $hasSiblingShellPlacement = true;
                break;
            }
        }
        $hasManifestNativePlacement = false;
        foreach ((array) ($rawManifest['placements'] ?? []) as $mp) {
            if (is_array($mp)
                && in_array($mp['render_mode'] ?? null, ['native_packman_panel', 'declarative_sdui'], true)
                && is_array($mp['access_gate'] ?? null)
                && ($mp['access_gate']['require_app_seat'] ?? false) === true) {
                $hasManifestNativePlacement = true;
                break;
            }
        }
        $placementsOk = count($module->placements()) >= 1 && $hasSiblingShellPlacement && $hasManifestNativePlacement;

        // Verify N-1 AiFinaExportPort pull + ack cursor behavior via LegacyAiFinaExportFacade
        $inMemoryDb = $this->makeInMemoryExportConnection();
        $exportPort = new LegacyAiFinaExportFacade($inMemoryDb);
        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $batch = $exportPort->pullAccount62Batch($accountId, $companyId);
        $ack = $exportPort->ackAccount62Cursor(
            $accountId,
            $companyId,
            $batch->nextCursorSeq,
            UuidV7::generate(),
            $batch->batchReceiptSha256,
        );
        $n1ExportPassed = $contractsOk && $ack->ackedCursorSeq === $batch->nextCursorSeq;

        // Verify MCP `aifina_*` tools require personal `app:accounting` seat
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
        $toolRegistry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $toolRegistry->registerCanonicalAiAndAifinaTools();
        $goldenDealUuid = '01945000-0000-7000-8000-000000000007';
        $goldenOrgId = 'org_01JFX000000000000000000001';
        $goldenCanonicalText = '{"advanceLockApplied":true,"advanceLockRate":"91.80","asOfUtc":"2026-12-14T10:00:00Z","currency":"RUB","dealUuid":"01945000-0000-7000-8000-000000000007","invoicedMinor":"15000000","invoices":[{"docId":"doc_01JFX000000000000000000099","paidMinor":"9000000","status":"partially_paid","totalMinor":"15000000"}],"orgId":"org_01JFX000000000000000000001","outstandingMinor":"6000000","paidMinor":"9000000","schema_version":"aifina.federation.f01_settlement_status.v1","settlementState":"partially_paid"}';
        $goldenRawBody = json_encode((object) [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => (object) [
                'structuredContent' => json_decode($goldenCanonicalText, false, 64, JSON_THROW_ON_ERROR),
                'content' => [(object) ['type' => 'text', 'text' => $goldenCanonicalText]],
                'isError' => false,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $f01SchemaPath = dirname(__DIR__, 3).'/apps/ai/config/federation/schemas/f01-deal-settlement.v1.schema.json';
        $f01OutputSchema = json_decode((string) file_get_contents($f01SchemaPath), false, 64, JSON_THROW_ON_ERROR);
        $f01LiveDescriptorJson = (new JcsCanonicalizer())->canonicalizeValue((object) [
            '_meta' => (object) [
                'ability' => 'treasury.calendar.read',
                'ai_forbidden' => false,
                'annotations' => (object) [
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => false,
                    'readOnlyHint' => true,
                ],
                'com.axioma/schemaPin' => 'sha256:e6adf1d68f4777fea030069060fe6992c5764caae20216158598388b3cab603c',
                'dev.agentools/action' => (object) [
                    'confirmation' => 'none',
                    'idempotentCommit' => true,
                    'idempotent_commit' => true,
                    'sideEffect' => 'read',
                    'side_effect' => 'read',
                ],
                'id' => 'F01',
                'tier' => 0,
            ],
            'annotations' => (object) [
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'readOnlyHint' => true,
            ],
            'description' => 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
            'inputSchema' => (object) [
                'additionalProperties' => false,
                'properties' => (object) [
                    'dealUuid' => (object) [
                        'type' => 'string',
                        'x-provenance' => 'llm_free',
                    ],
                ],
                'required' => ['dealUuid'],
                'type' => 'object',
            ],
            'name' => 'aifina_federation_get_deal_settlement_status',
            'outputSchema' => $f01OutputSchema,
            'x-provenance' => 'S03.04',
        ], false);

        $executor = new WireOperationMcpExecutor(
            catalog: new DynamicToolsetCatalog($toolRegistry),
            proxymaAifinaInvoker: static fn (): array => [
                'http_status' => 200,
                'raw_body' => $goldenRawBody,
            ],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:sim',
            liveAifinaSchemaProvider: static function (string $toolName) use ($toolRegistry, $f01LiveDescriptorJson): string|array|null {
                if ($toolName === 'aifina_federation_get_deal_settlement_status') {
                    return $f01LiveDescriptorJson;
                }
                $desc = $toolRegistry->v2Descriptor($toolName);
                if ($desc === null) {
                    return null;
                }

                return [
                    'name' => (string) $desc['name'],
                    'description' => (string) $desc['description'],
                    'inputSchema' => is_array($desc['input_schema'] ?? null) ? $desc['input_schema'] : [],
                ];
            },
            proxymaHmacSecret: 'provision-sim-hmac-secret',
            aifinaTenantOrgResolver: static fn (): string => $goldenOrgId,
            aifinaDealOwnershipChecker: static fn (FlexMcpScopeContext $scope, string $dealUuid): bool => $dealUuid === $goldenDealUuid,
        );

        $mcpDeniedWithoutSeat = false;
        try {
            $_denied = (new AifinaFederationGetDealSettlementStatusQuery($executor))->executeWithScope(
                new AifinaFederationGetDealSettlementStatusInput($goldenDealUuid),
                $this->makeMcpScope($accountId, $companyId, []),
                5_000_000_000,
                1_000_000_000,
            );
        } catch (DomainProblem $problem) {
            $mcpDeniedWithoutSeat = $problem->httpStatus() === 403 && $problem->errorCode === 'access.app_seat_required';
        }

        $settlement = (new AifinaFederationGetDealSettlementStatusQuery($executor))->executeWithScope(
            new AifinaFederationGetDealSettlementStatusInput($goldenDealUuid),
            $this->makeMcpScope($accountId, $companyId, ['app:accounting']),
            5_000_000_000,
            1_000_000_000,
        );
        $mcpAllowedWithSeat = $settlement->outstandingMinor === '6000000'
            && $settlement->canonicalJcsJson === $goldenCanonicalText;

        $snapshotInfo = $this->verifyGenericSnapshot($preset);
        $passed = $snapshotInfo['passed'] === true
            && $externalDbIsolated
            && $placementsOk
            && $n1ExportPassed
            && $mcpDeniedWithoutSeat
            && $mcpAllowedWithSeat;

        return [
            'passed' => $passed,
            'snapshot_bytes' => $snapshotInfo['snapshot_bytes'],
            'custody_proof_verified' => $snapshotInfo['custody_proof_verified'],
            'external_db_isolation_verified' => $externalDbIsolated,
            'placements_count' => count($module->placements()),
            'federated_shell_placement_verified' => $placementsOk,
            'n1_export_port_passed' => $n1ExportPassed,
            'aifina_n1_cursor_passed' => $n1ExportPassed,
            'mcp_seat_gate_verified' => $mcpDeniedWithoutSeat && $mcpAllowedWithSeat,
        ];
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return array<string, mixed>
     */
    private function verifyEnterpriseFull(array $preset): array
    {
        $roles = ClusterRoleCatalog::roleDefinitions();
        $roleCount = count($roles);
        $account = is_array($preset['accounts'][0] ?? null) ? $preset['accounts'][0] : [];
        $companyCount = count((array) ($account['initial_companies'] ?? []));
        $deptCount = count((array) ($account['departments'] ?? []));

        // Verify ALL 4 FLS contours: read, write, query_anti_oracle, export_mcp_rag
        $policy = ResolvedFieldPolicy::resolve(
            ['title', 'salary', 'cost_price', 'margin', 'contact.phone'],
            [
                'default_mode' => 'read_write',
                'fields' => [
                    'title' => ['mode' => 'read_write'],
                    'salary' => ['mode' => 'hidden'],
                    'cost_price' => ['mode' => 'hidden'],
                    'margin' => ['mode' => 'masked', 'mask_strategy' => 'inn_tail'],
                    'contact.phone' => ['mode' => 'masked', 'mask_strategy' => 'phone_last4'],
                ],
            ],
        );
        $enforcer = new FieldPolicyEnforcer();
        $compiler = new LeakproofQueryCompiler($enforcer);

        // Contour 1: Read (hides salary, masks phone, nullifies aggregates on Hidden/Masked)
        $readSanitized = $enforcer->sanitizeRecord('sales.deal', [
            'title' => 'Enterprise Contract',
            'salary' => 500000,
            'contact' => ['phone' => '+79991234567'],
        ], $policy);
        $contourReadOk = !array_key_exists('salary', $readSanitized)
            && is_array($readSanitized['contact'] ?? null)
            && str_contains((string) ($readSanitized['contact']['phone'] ?? ''), '45-67')
            && str_contains((string) ($readSanitized['contact']['phone'] ?? ''), '***')
            && $readSanitized['contact']['phone'] !== '+79991234567';

        // Contour 2: Write anti-oracle (Tx0 denies Hidden/Masked/ReadOnly writes before DB lookup)
        $contourWriteOk = false;
        try {
            $enforcer->assertWritableOrFail('sales.deal', ['salary'], $policy);
        } catch (DomainProblem $problem) {
            $contourWriteOk = $problem->httpStatus() === 403 && $problem->errorCode === 'access.fls_field_write_denied';
        }

        // Contour 3: Query anti-oracle (blocks filtering on Hidden/Masked fields)
        $contourQueryAntiOracleOk = false;
        try {
            $_plan = $compiler->compile(
                [
                    'entity_type' => 'sales.deal',
                    'select' => ['id', 'title'],
                    'filters' => [['field' => 'salary', 'op' => '=', 'value' => 500000]],
                ],
                [
                    'account_id' => UuidV7::generate(),
                    'company_id' => UuidV7::generate(),
                    'actor_id' => UuidV7::generate(),
                    'active_role_id' => UuidV7::generate(),
                    'fls_policy' => $policy,
                ],
            );
        } catch (DomainProblem $problem) {
            $contourQueryAntiOracleOk = $problem->httpStatus() === 403;
        }

        // Contour 4: Export / MCP / RAG strips both Hidden AND Masked fields
        $ragSanitized = $enforcer->sanitizeRecord('sales.deal', [
            'title' => 'Enterprise Contract',
            'salary' => 500000,
            'contact' => ['phone' => '+79991234567'],
        ], $policy, isExportContext: true, isRagContext: true);
        $ragHeaders = $enforcer->exportHeaders(['title', 'salary', 'margin', 'contact.phone'], $policy, isRagContext: true);
        $contourExportMcpRagOk = !array_key_exists('salary', $ragSanitized)
            && !array_key_exists('phone', (array) ($ragSanitized['contact'] ?? []))
            && $ragHeaders === ['title'];

        $flsOk = $policy->mode('salary') === FieldPolicyMode::Hidden
            && $policy->mode('contact.phone') === FieldPolicyMode::Masked
            && $contourReadOk
            && $contourWriteOk
            && $contourQueryAntiOracleOk
            && $contourExportMcpRagOk;

        // Golden Template schema_digest cryptographic verification via SchemaDigestCalculator
        $tplKeypair = sodium_crypto_sign_keypair();
        $tplSecret = sodium_crypto_sign_secretkey($tplKeypair);
        $tplPublic = sodium_crypto_sign_publickey($tplKeypair);
        $jcs = new JcsCanonicalizer();
        $digestCalculator = new SchemaDigestCalculator();
        $templateDigest = hash('sha256', $jcs->canonicalizeValue([
            'digest_version' => 1,
            'pg_major' => 19,
            'cluster_roles' => $roleCount,
            'fls_contours' => ['read', 'write', 'query_anti_oracle', 'export_mcp_rag'],
        ]));
        $sigB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_detached(SchemaDigestCalculator::SIGNATURE_DOMAIN.$templateDigest, $tplSecret)), '+/', '-_'), '=');
        $pubB64 = rtrim(strtr(base64_encode($tplPublic), '+/', '-_'), '=');
        $tamperedDigest = ($templateDigest[0] === '0' ? '1' : '0').substr($templateDigest, 1);
        $digestVerified = $digestCalculator->verifySignature($templateDigest, $sigB64, $pubB64)
            && !$digestCalculator->verifySignature($tamperedDigest, $sigB64, $pubB64);

        $snapshotInfo = $this->verifyGenericSnapshot($preset);
        $passed = $snapshotInfo['passed'] === true
            && $roleCount === 33
            && $companyCount === 3
            && $deptCount >= 6
            && $flsOk
            && $digestVerified;

        return [
            'passed' => $passed,
            'snapshot_bytes' => $snapshotInfo['snapshot_bytes'],
            'custody_proof_verified' => $snapshotInfo['custody_proof_verified'],
            'cluster_roles_count' => $roleCount,
            'companies_count' => $companyCount,
            'departments_count' => $deptCount,
            'fls_four_contours_verified' => $flsOk,
            'fls_contours_checked' => [
                'read' => $contourReadOk,
                'write' => $contourWriteOk,
                'query_anti_oracle' => $contourQueryAntiOracleOk,
                'export_mcp_rag' => $contourExportMcpRagOk,
            ],
            'golden_template_digest_verified' => $digestVerified,
            'golden_template_schema_digest' => $templateDigest,
        ];
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return array{passed: bool, snapshot_bytes: int, custody_proof_verified: bool}
     */
    private function verifyGenericSnapshot(array $preset): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner(new JcsCanonicalizer());
        $accountId = UuidV7::generate();
        $userId = UuidV7::generate();
        $allocId = UuidV7::generate();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $slots = [];
        foreach ((array) ($preset['vertical_slots'] ?? []) as $slot) {
            $slotStr = (string) $slot;
            $slots[$slotStr] = [
                'licensing_mode' => $slotStr === 'app:accounting' ? 'hybrid_base_plus_seats' : 'per_seat_subset',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'state' => 'active',
                'grace_ends_at' => null,
            ];
        }

        $signed = $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: 1,
            policyEpoch: 1,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'enterprise',
                'purchased_seats' => 50,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'grace_ends_at' => null,
            ],
            slots: $slots,
            features: ['crm.core.enabled' => true],
            limits: ['org.companies.limit' => 25],
            keyId: self::SNAPSHOT_KEY_ID,
            secretKey: $secretKey,
            issuedAt: $now,
        );

        $proof = $signer->signCustodyProof($accountId, 'plan:base', $userId, $allocId, 1, $secretKey);
        $verified = $signer->verifyCustodyProof($accountId, 'plan:base', $userId, $allocId, 1, $proof, $publicKey);

        return [
            'passed' => $signed['size_bytes'] < Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES && $verified,
            'snapshot_bytes' => $signed['size_bytes'],
            'custody_proof_verified' => $verified,
        ];
    }

    /**
     * @return array{
     *     payload: array<string, mixed>,
     *     jcs_json: string,
     *     payload_sha256: string,
     *     signature_ed25519: string,
     *     signature_hex: string,
     *     size_bytes: int
     * }
     */
    private function signPoolSnapshot(
        Ed25519SnapshotSigner $signer,
        string $accountId,
        SeatPoolRepository $poolRepo,
        string $secretKey,
        int $revision,
        DateTimeImmutable $now,
    ): array {
        $pools = $poolRepo->findAllPoolsForAccount($accountId);
        $base = $pools['plan:base'];
        $slots = [];
        foreach ($pools as $slotKey => $p) {
            if ($slotKey === 'plan:base') {
                continue;
            }
            $slots[$slotKey] = [
                'licensing_mode' => $p['licensing_mode'],
                'purchased_seats' => $p['purchased_seats'],
                'grace_excess_seats' => $p['grace_excess_seats'],
                'pool_epoch' => $p['pool_epoch'],
                'state' => $p['pool_state'],
                'grace_ends_at' => $p['grace_ends_at'],
            ];
        }

        return $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: $revision,
            policyEpoch: $revision,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'base',
                'purchased_seats' => $base['purchased_seats'],
                'grace_excess_seats' => $base['grace_excess_seats'],
                'pool_epoch' => $base['pool_epoch'],
                'grace_ends_at' => $base['grace_ends_at'],
            ],
            slots: $slots,
            features: ['crm.core.enabled' => true, 'construction.ks2_ks3.enabled' => true],
            limits: ['org.companies.limit' => 5],
            keyId: self::SNAPSHOT_KEY_ID,
            secretKey: $secretKey,
            issuedAt: $now,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     account_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     status: string,
     *     is_pinned: bool,
     *     custody_proof: string,
     *     signing_kid: string,
     *     pool_epoch: int,
     *     assigned_by: string,
     *     assigned_at: string,
     *     revoked_at: string|null,
     *     updated_at: string
     * }|null
     */
    private function readInMemorySeat(SeatAllocationRepository $allocRepo, string $accountId, string $userId, string $slotKey): ?array
    {
        foreach ($allocRepo->findLiveForUser($accountId, $userId) as $row) {
            if ($row['slot_key'] === $slotKey) {
                return [
                    'id' => $row['id'],
                    'account_id' => $row['account_id'],
                    'cp_allocation_id' => $row['id'],
                    'slot_key' => $row['slot_key'],
                    'user_id' => $row['user_id'],
                    'seat_ordinal' => $row['seat_ordinal'],
                    'status' => $row['state'],
                    'is_pinned' => $row['is_pinned'],
                    'custody_proof' => $row['custody_proof'],
                    'signing_kid' => $row['signing_kid'],
                    'pool_epoch' => $row['pool_epoch'],
                    'assigned_by' => $row['assigned_by'],
                    'assigned_at' => $row['created_at'],
                    'revoked_at' => $row['released_at'],
                    'updated_at' => $row['updated_at'],
                ];
            }
        }

        return null;
    }

    /** @return array{0: SeatPoolRepository, 1: SeatAllocationRepository} */
    private function makeInMemorySeatRepositories(): array
    {
        $state = new \stdClass();
        $state->pools = [];
        $state->allocs = [];

        $poolRepo = new class($state) implements SeatPoolRepository {
            public function __construct(private readonly \stdClass $state) {}

            public function transaction(callable $callback): mixed
            {
                return $callback();
            }

            public function lockPoolsCanonical(string $accountId, array $slotKeys): array
            {
                $out = [];
                foreach ($slotKeys as $slot) {
                    $p = $this->findPool($accountId, $slot);
                    if ($p !== null) {
                        $out[$slot] = $p;
                    }
                }

                return $out;
            }

            public function lockAllPoolsForAccountCanonical(string $accountId): array
            {
                return $this->findAllPoolsForAccount($accountId);
            }

            public function findPool(string $accountId, string $slotKey): ?array
            {
                foreach ($this->state->pools as $p) {
                    if ($p['account_id'] === $accountId && $p['slot_key'] === $slotKey) {
                        return $p;
                    }
                }

                return null;
            }

            public function findAllPoolsForAccount(string $accountId): array
            {
                $out = [];
                foreach ($this->state->pools as $p) {
                    if ($p['account_id'] === $accountId) {
                        $out[$p['slot_key']] = $p;
                    }
                }

                return $out;
            }

            public function findDueGracePools(string $asOfIso8601, int $limit = 100): array
            {
                $out = [];
                foreach ($this->state->pools as $p) {
                    if ($p['pool_state'] === AccountSeatPool::STATE_GRACE_OVER_QUOTA
                        && $p['grace_ends_at'] !== null
                        && $p['grace_ends_at'] <= $asOfIso8601) {
                        $out[] = $p;
                    }
                }

                return array_slice($out, 0, $limit);
            }

            public function upsertPool(array $pool): void
            {
                $this->state->pools[$pool['id']] = $pool;
            }

            public function savePoolState(
                string $poolId,
                int $purchasedSeats,
                int $assignedSeats,
                int $graceExcessSeats,
                string $poolState,
                ?string $graceStartedAt,
                ?string $graceEndsAt,
                int $poolEpoch,
            ): array {
                $p = $this->state->pools[$poolId];
                $p['purchased_seats'] = $purchasedSeats;
                $p['assigned_seats'] = $assignedSeats;
                $p['grace_excess_seats'] = $graceExcessSeats;
                $p['pool_state'] = $poolState;
                $p['grace_started_at'] = $graceStartedAt;
                $p['grace_ends_at'] = $graceEndsAt;
                $p['pool_epoch'] = $poolEpoch;
                $this->state->pools[$poolId] = $p;

                return $p;
            }
        };

        $allocRepo = new class($state) implements SeatAllocationRepository {
            public function __construct(private readonly \stdClass $state) {}

            public function findById(string $accountId, string $allocationId): ?array
            {
                $row = $this->state->allocs[$allocationId] ?? null;

                return $row !== null && $row['account_id'] === $accountId ? $row : null;
            }

            public function findByIdempotencyKey(string $accountId, string $idempotencyKey): ?array
            {
                foreach ($this->state->allocs as $row) {
                    if ($row['account_id'] === $accountId && $row['idempotency_key'] === $idempotencyKey) {
                        return $row;
                    }
                }

                return null;
            }

            public function findLiveByPoolAndUser(string $poolId, string $userId): ?array
            {
                foreach ($this->state->allocs as $row) {
                    if ($row['pool_id'] === $poolId
                        && $row['user_id'] === $userId
                        && $row['state'] !== SeatAllocation::STATE_RELEASED) {
                        return $row;
                    }
                }

                return null;
            }

            public function findLiveForUser(string $accountId, string $userId): array
            {
                $out = [];
                foreach ($this->state->allocs as $row) {
                    if ($row['account_id'] === $accountId
                        && $row['user_id'] === $userId
                        && $row['state'] !== SeatAllocation::STATE_RELEASED) {
                        $out[] = $row;
                    }
                }

                return $out;
            }

            public function findLiveForPoolOrderedForUpdate(string $poolId): array
            {
                $out = [];
                foreach ($this->state->allocs as $row) {
                    if ($row['pool_id'] === $poolId && $row['state'] !== SeatAllocation::STATE_RELEASED) {
                        $out[] = $row;
                    }
                }
                usort($out, static function (array $a, array $b): int {
                    $pinCmp = ((int) $b['is_pinned']) <=> ((int) $a['is_pinned']);
                    if ($pinCmp !== 0) {
                        return $pinCmp;
                    }
                    $ordCmp = $a['seat_ordinal'] <=> $b['seat_ordinal'];

                    return $ordCmp !== 0 ? $ordCmp : strcmp($a['id'], $b['id']);
                });

                return $out;
            }

            public function findOccupiedOrdinalsForPool(string $poolId): array
            {
                $out = [];
                foreach ($this->findLiveForPoolOrderedForUpdate($poolId) as $row) {
                    $out[] = $row['seat_ordinal'];
                }

                return $out;
            }

            public function insertReservedLeaseIdempotent(array $allocation): array
            {
                $existing = $this->findByIdempotencyKey($allocation['account_id'], $allocation['idempotency_key']);
                if ($existing !== null) {
                    return ['record' => $existing, 'inserted' => false];
                }
                $this->state->allocs[$allocation['id']] = $allocation;

                return ['record' => $allocation, 'inserted' => true];
            }

            public function confirmLease(string $accountId, string $allocationId): ?array
            {
                $row = $this->findById($accountId, $allocationId);
                if ($row === null) {
                    return null;
                }
                $row['state'] = SeatAllocation::STATE_ACTIVE;
                $row['lease_expires_at'] = null;
                $this->state->allocs[$allocationId] = $row;

                return $row;
            }

            public function markReleased(string $allocationId, string $reason, string $releasedAtIso8601): ?array
            {
                $row = $this->state->allocs[$allocationId] ?? null;
                if ($row === null) {
                    return null;
                }
                $row['state'] = SeatAllocation::STATE_RELEASED;
                $row['release_reason'] = $reason;
                $row['released_at'] = $releasedAtIso8601;
                $this->state->allocs[$allocationId] = $row;

                return $row;
            }

            public function updateStateAndProof(
                string $allocationId,
                string $state,
                int $poolEpoch,
                string $custodyProof,
                string $signingKid,
            ): array {
                $row = $this->state->allocs[$allocationId];
                $row['state'] = $state;
                $row['pool_epoch'] = $poolEpoch;
                $row['custody_proof'] = $custodyProof;
                $row['signing_kid'] = $signingKid;
                $this->state->allocs[$allocationId] = $row;

                return $row;
            }

            public function setPinned(string $accountId, string $allocationId, bool $isPinned): ?array
            {
                $row = $this->findById($accountId, $allocationId);
                if ($row === null) {
                    return null;
                }
                $row['is_pinned'] = $isPinned;
                $this->state->allocs[$allocationId] = $row;

                return $row;
            }

            public function findExpiredReservedLeases(string $asOfIso8601, int $limit = 200): array
            {
                $out = [];
                foreach ($this->state->allocs as $row) {
                    if ($row['state'] === SeatAllocation::STATE_RESERVED_LEASE
                        && $row['lease_expires_at'] !== null
                        && $row['lease_expires_at'] <= $asOfIso8601) {
                        $out[] = $row;
                    }
                }

                return array_slice($out, 0, $limit);
            }
        };

        return [$poolRepo, $allocRepo];
    }

    /** @param list<string> $seats */
    private function makeMcpScope(string $accountId, string $companyId, array $seats): FlexMcpScopeContext
    {
        $actorId = UuidV7::generate();
        $roleId = UuidV7::generate();
        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            userAppSeats: $seats,
            tariffSnapshotId: 'snap_sim_aifina',
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_'.str_replace('-', '', $accountId),
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: ['plan:base', 'app:accounting'],
            accountTariffFeatures: ['ai.mcp.enabled', 'aifina.core.enabled'],
            userAppSeats: $seats,
            activeRoleCapabilities: ['ai.mcp.discover', 'treasury.calendar.read', 'aifina.ledger.view'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_sim_aifina',
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
        );
    }

    private function hasLiveControlPlaneEnv(): bool
    {
        if (getenv('CHASSIS_UNIT_TEST') === '1'
            || getenv('DB_USERNAME') === 'unit_sinkhole'
            || getenv('DB_PORT') === '1') {
            return false;
        }

        $dbHost = getenv('DB_HOST');
        $cpHost = getenv('FLEXCRM_DB_CONTROL_HOST');

        return (is_string($dbHost) && $dbHost !== '') || (is_string($cpHost) && $cpHost !== '');
    }

    private function makeInMemoryExportConnection(): ConnectionInterface
    {
        return new class implements ConnectionInterface {
            /** @var array<string, array<string, mixed>> */
            private array $cursors = [];

            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return list<mixed>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return [[
                    'id' => '01960000-0000-7000-8000-000000000801',
                    'operation_id' => '01960000-0000-7000-8000-000000000802',
                    'idempotency_key' => 'sim-export-1',
                    'source_event_type' => 'core.finance.document_ready.v1',
                    'source_entity_ref' => 'construction.ks2_act:01960000-0000-7000-8000-000000000803',
                    'document_revision' => 1,
                    'accounting_account_code' => '62.01',
                    'total_net_minor' => 100000,
                    'total_vat_minor' => 22000,
                    'total_gross_minor' => 122000,
                    'payload_jcs' => '{"document_number":"KS2-SIM-1"}',
                    'payload_jcs_sha256' => hash('sha256', '{"document_number":"KS2-SIM-1"}'),
                    'delivery_state' => 'pending',
                    'cursor_seq' => 1,
                    'created_at' => '2026-12-04T12:00:00Z',
                ]];
            }

            /** @param list<mixed> $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $key = ((string) ($bindings[0] ?? '')).'|'.((string) ($bindings[1] ?? '')).'|'.((string) ($bindings[2] ?? 'account_62'));

                return isset($this->cursors[$key]) ? (object) $this->cursors[$key] : null;
            }

            /** @param list<mixed> $bindings */
            public function statement($query, $bindings = []): bool
            {
                if (str_contains((string) $query, 'aifina_export_cursors')) {
                    $key = ((string) ($bindings[0] ?? '')).'|'.((string) ($bindings[1] ?? '')).'|'.((string) ($bindings[2] ?? 'account_62'));
                    $this->cursors[$key] = [
                        'acked_cursor_seq' => (int) ($bindings[3] ?? 0),
                        'last_ack_operation_id' => (string) ($bindings[4] ?? ''),
                        'last_ack_receipt_sha256' => (string) ($bindings[5] ?? ''),
                    ];
                }

                return true;
            }

            /** @param list<mixed> $bindings */
            public function affectingStatement($query, $bindings = []): int { return 1; }
            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function table($table, $as = null): \Illuminate\Database\Query\Builder { throw new \BadMethodCallException(); }
            public function raw($value): \Illuminate\Contracts\Database\Query\Expression { throw new \BadMethodCallException(); }
            /** @param list<mixed> $bindings */
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return Generator<int, mixed>
             */
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            /** @param list<mixed> $bindings */
            public function insert($query, $bindings = []): bool { return true; }
            /** @param list<mixed> $bindings */
            public function update($query, $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function delete($query, $bindings = []): int { return 0; }
            public function unprepared($query): bool { return true; }
            /**
             * @param  list<mixed>  $bindings
             * @return list<mixed>
             */
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            /** @param int|null $toLevel */
            public function rollBack($toLevel = null): void {}
            public function transactionLevel(): int { return 0; }
            /** @return list<mixed> */
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'sim_memory'; }
        };
    }
}
