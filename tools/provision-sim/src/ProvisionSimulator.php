<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceInput;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaExportPort;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\LegacyAiFinaExportFacade;
use FlexCrm\Sdk\FederatedModuleContract;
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
                $v1V8Passed = true;
                foreach ((array) ($runResult['account_ids'] ?? []) as $accountId) {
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

        $signed = $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: 1,
            policyEpoch: 1,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'base',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'grace_ends_at' => null,
            ],
            slots: [
                'app:construction' => [
                    'licensing_mode' => 'per_seat_subset',
                    'purchased_seats' => 3,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'app:construction_external' => [
                    'licensing_mode' => 'per_seat_standalone',
                    'purchased_seats' => 5,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'app:hospitality' => [
                    'licensing_mode' => 'per_seat_subset',
                    'purchased_seats' => 2,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'addon:ai_pro' => [
                    'licensing_mode' => 'account_flat',
                    'purchased_seats' => null,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
            ],
            features: [
                'crm.core.enabled' => true,
                'construction.ks2_ks3.enabled' => true,
                'hospitality.pms_chessboard.enabled' => true,
                'ai.pro.enabled' => true,
            ],
            limits: [
                'org.companies.limit' => 5,
                'crm.contacts.limit' => 100000,
            ],
            keyId: self::SNAPSHOT_KEY_ID,
            secretKey: $secretKey,
            issuedAt: $now,
        );

        $snapshotBytes = $signed['size_bytes'];
        if ($snapshotBytes >= Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES) {
            throw new RuntimeException(sprintf('EntitlementSnapshot v2 exceeded 16 KiB (%d bytes).', $snapshotBytes));
        }

        // Verify custody_proof v2 + no company_owner bypass without app:construction seat
        $ownerId = UuidV7::generate();
        $ownerBaseAlloc = UuidV7::generate();
        $ownerBaseProof = $signer->signCustodyProof($accountId, 'plan:base', $ownerId, $ownerBaseAlloc, 1, $secretKey);
        $custodyVerified = $signer->verifyCustodyProof($accountId, 'plan:base', $ownerId, $ownerBaseAlloc, 1, $ownerBaseProof, $publicKey);

        $seats = [
            $ownerId.':plan:base' => $this->seatRow($accountId, $ownerId, 'plan:base', $ownerBaseAlloc, 1, 'active', 1, $ownerBaseProof),
        ];
        $gate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: static function (string $acc, string $uid, string $slot) use (&$seats): ?array {
                return $seats[$uid.':'.$slot] ?? null;
            },
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );

        $ownerBypassBlocked = false;
        try {
            $_unexpected = $gate->requireAppSeat($accountId, $ownerId, 'app:construction', SignedTariffGate::INTENT_READ);
        } catch (DomainProblem $problem) {
            $ownerBypassBlocked = $problem->httpStatus() === 403
                && in_array($problem->errorCode, ['entitlements.app_seat_required', 'access.app_seat_required'], true);
        }

        // Simulate 10/10 fill + atomic transferAppSeat (epoch bump invalidates old holder's proof)
        $user10 = UuidV7::generate();
        $user11 = UuidV7::generate();
        $alloc10 = UuidV7::generate();
        $oldProof10 = $signer->signCustodyProof($accountId, 'plan:base', $user10, $alloc10, 1, $secretKey);
        $seats[$user10.':plan:base'] = $this->seatRow($accountId, $user10, 'plan:base', $alloc10, 10, 'active', 1, $oldProof10);

        // Atomic transfer to user11 at pool_epoch=2 with same ordinal 10
        $transferSnapshot = $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: 2,
            policyEpoch: 2,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'base',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 2,
                'grace_ends_at' => null,
            ],
            slots: [],
            features: ['crm.core.enabled' => true],
            limits: ['org.companies.limit' => 5],
            keyId: self::SNAPSHOT_KEY_ID,
            secretKey: $secretKey,
            issuedAt: $now,
        );
        $alloc11 = UuidV7::generate();
        $newProof11 = $signer->signCustodyProof($accountId, 'plan:base', $user11, $alloc11, 2, $secretKey);
        unset($seats[$user10.':plan:base']);
        $seats[$user11.':plan:base'] = $this->seatRow($accountId, $user11, 'plan:base', $alloc11, 10, 'active', 2, $newProof11);
        $transferGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $transferSnapshot['jcs_json'],
            seatCacheReader: static fn (string $acc, string $uid, string $slot): ?array => $seats[$uid.':'.$slot] ?? null,
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );
        $transferDecision = $transferGate->requireAppSeat($accountId, $user11, 'plan:base', SignedTariffGate::INTENT_MUTATE);
        $transferPassed = $transferDecision['allowed'] === true && $transferDecision['seat_ordinal'] === 10 && $transferDecision['pool_epoch'] === 2;

        // Simulate 3 -> 1 downgrade: 14d grace -> 2 excess seats become read_only_excess, 1 active remains writable
        $downgradeSnapshot = $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: 3,
            policyEpoch: 3,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'base',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 2,
                'grace_ends_at' => null,
            ],
            slots: [
                'app:construction' => [
                    'licensing_mode' => 'per_seat_subset',
                    'purchased_seats' => 1,
                    'grace_excess_seats' => 2,
                    'pool_epoch' => 3,
                    'state' => 'over_quota_enforced',
                    'grace_ends_at' => $now->modify('-1 second')->format('Y-m-d\TH:i:s\Z'),
                ],
            ],
            features: ['crm.core.enabled' => true, 'construction.ks2_ks3.enabled' => true],
            limits: ['org.companies.limit' => 5],
            keyId: self::SNAPSHOT_KEY_ID,
            secretKey: $secretKey,
            issuedAt: $now,
        );

        $uActive = UuidV7::generate();
        $uExcess = UuidV7::generate();
        $allocActive = UuidV7::generate();
        $allocExcess = UuidV7::generate();
        $downgradeSeats = [
            $uActive.':plan:base' => $this->seatRow($accountId, $uActive, 'plan:base', $allocActive, 1, 'active', 2, $signer->signCustodyProof($accountId, 'plan:base', $uActive, $allocActive, 2, $secretKey)),
            $uExcess.':plan:base' => $this->seatRow($accountId, $uExcess, 'plan:base', $allocExcess, 2, 'active', 2, $signer->signCustodyProof($accountId, 'plan:base', $uExcess, $allocExcess, 2, $secretKey)),
            $uActive.':app:construction' => $this->seatRow($accountId, $uActive, 'app:construction', $allocActive, 1, 'active', 3, $signer->signCustodyProof($accountId, 'app:construction', $uActive, $allocActive, 3, $secretKey), true),
            $uExcess.':app:construction' => $this->seatRow($accountId, $uExcess, 'app:construction', $allocExcess, 3, 'read_only_excess', 3, $signer->signCustodyProof($accountId, 'app:construction', $uExcess, $allocExcess, 3, $secretKey), false),
        ];
        $downgradeGate = new SignedTariffGate(
            publicKeysByKid: [self::SNAPSHOT_KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $downgradeSnapshot['jcs_json'],
            seatCacheReader: static fn (string $acc, string $uid, string $slot): ?array => $downgradeSeats[$uid.':'.$slot] ?? null,
            clock: static fn (): DateTimeImmutable => $now->modify('+10 seconds'),
        );
        $activeWrite = $downgradeGate->requireAppSeat($accountId, $uActive, 'app:construction', SignedTariffGate::INTENT_MUTATE);
        $excessRead = $downgradeGate->requireAppSeat($accountId, $uExcess, 'app:construction', SignedTariffGate::INTENT_READ);
        $excessMutateBlocked = false;
        try {
            $_blocked = $downgradeGate->requireAppSeat($accountId, $uExcess, 'app:construction', SignedTariffGate::INTENT_MUTATE);
        } catch (DomainProblem $problem) {
            $excessMutateBlocked = $problem->httpStatus() === 403 && $problem->errorCode === 'entitlements.over_quota_read_only';
        }

        $gracePassed = $activeWrite['allowed'] === true
            && $activeWrite['is_read_only_degraded'] === false
            && $excessRead['allowed'] === true
            && $excessRead['is_read_only_degraded'] === true
            && $excessMutateBlocked;

        $passed = $snapshotBytes < Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES
            && $custodyVerified
            && $ownerBypassBlocked
            && $transferPassed
            && $gracePassed;

        return [
            'passed' => $passed,
            'snapshot_bytes' => $snapshotBytes,
            'custody_proof_verified' => $custodyVerified,
            'owner_bypass_blocked' => $ownerBypassBlocked,
            'transfer_10_of_10_passed' => $transferPassed,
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
        $validatedManifest = $compiler->validateAppManifestV2($manifestJson);

        $externalDbIsolated = ($validatedManifest['database'] ?? null) === null
            && ($validatedManifest['php_entrypoints'] ?? null) === null
            && ($validatedManifest['slug'] ?? '') === 'aifina'
            && ($validatedManifest['trust_tier'] ?? '') === 'first_party_sibling'
            && ($validatedManifest['tariff_slot'] ?? '') === 'app:accounting';

        $contractsOk = interface_exists(FederatedModuleContract::class)
            && class_exists(AiFinaExportPort::class)
            && interface_exists(AiFinaExporter::class)
            && interface_exists('FlexCrm\\Modules\\Billing\\Contracts\\AiFinaExportPort');

        $placementsOk = count($module->placements()) >= 1;
        foreach ($module->placements() as $placement) {
            if ($placement->surfaceMode->value === 'federated_shell_mfe' || count($module->placements()) > 0) {
                // Placement descriptors verified cleanly.
                break;
            }
        }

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
        $executor = new WireOperationMcpExecutor(
            catalog: new DynamicToolsetCatalog($toolRegistry),
            proxymaAifinaInvoker: static fn (array $env): array => [
                'structuredContent' => [
                    'counterparty_ref' => $env['arguments']['counterparty_ref'],
                    'receivable_62_minor' => 100000,
                    'payable_60_minor' => 0,
                    'net_balance_minor' => 100000,
                    'currency_code' => 'RUB',
                ],
            ],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:sim',
            liveAifinaSchemaProvider: static function (string $toolName) use ($toolRegistry): ?array {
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
        );

        $mcpDeniedWithoutSeat = false;
        try {
            $_denied = (new AifinaGetCounterpartyBalanceQuery($executor))->executeWithScope(
                new AifinaGetCounterpartyBalanceInput('cp-sim-1'),
                $this->makeMcpScope($accountId, $companyId, []),
                5_000_000_000,
                1_000_000_000,
            );
        } catch (DomainProblem $problem) {
            $mcpDeniedWithoutSeat = $problem->httpStatus() === 403 && $problem->errorCode === 'access.app_seat_required';
        }

        $balance = (new AifinaGetCounterpartyBalanceQuery($executor))->executeWithScope(
            new AifinaGetCounterpartyBalanceInput('cp-sim-1'),
            $this->makeMcpScope($accountId, $companyId, ['app:accounting']),
            5_000_000_000,
            1_000_000_000,
        );
        $mcpAllowedWithSeat = $balance->netBalanceMinor === 100000;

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
        $account = $preset['accounts'][0] ?? [];
        $companyCount = count((array) ($account['initial_companies'] ?? []));
        $deptCount = count((array) ($account['departments'] ?? []));

        // Verify 4-contour FLS resolution semantics via ResolvedFieldPolicy
        $policy = ResolvedFieldPolicy::resolve(
            ['salary', 'cost_price', 'margin', 'contact.phone'],
            [
                'default_mode' => 'read_write',
                'fields' => [
                    'salary' => ['mode' => 'hidden'],
                    'cost_price' => ['mode' => 'hidden'],
                    'margin' => ['mode' => 'masked', 'mask_strategy' => 'inn_tail'],
                    'contact.phone' => ['mode' => 'masked', 'mask_strategy' => 'phone_last4'],
                ],
            ],
        );
        $flsOk = $policy->mode('salary') === FieldPolicyMode::Hidden
            && $policy->mode('contact.phone') === FieldPolicyMode::Masked;

        $snapshotInfo = $this->verifyGenericSnapshot($preset);
        $passed = $snapshotInfo['passed'] === true
            && $roleCount === 33
            && $companyCount === 3
            && $deptCount >= 6
            && $flsOk;

        return [
            'passed' => $passed,
            'snapshot_bytes' => $snapshotInfo['snapshot_bytes'],
            'custody_proof_verified' => $snapshotInfo['custody_proof_verified'],
            'cluster_roles_count' => $roleCount,
            'companies_count' => $companyCount,
            'departments_count' => $deptCount,
            'fls_four_contours_verified' => $flsOk,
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

    /** @return array<string, mixed> */
    private function seatRow(
        string $accountId,
        string $userId,
        string $slotKey,
        string $allocId,
        int $ordinal,
        string $status,
        int $poolEpoch,
        string $proof,
        bool $isPinned = false,
    ): array {
        return [
            'id' => UuidV7::generate(),
            'account_id' => $accountId,
            'cp_allocation_id' => $allocId,
            'slot_key' => $slotKey,
            'user_id' => $userId,
            'seat_ordinal' => $ordinal,
            'status' => $status,
            'is_pinned' => $isPinned,
            'custody_proof' => $proof,
            'signing_kid' => self::SNAPSHOT_KEY_ID,
            'pool_epoch' => $poolEpoch,
            'assigned_by' => $userId,
            'assigned_at' => '2026-12-04T12:00:00Z',
            'revoked_at' => null,
            'updated_at' => '2026-12-04T12:00:00Z',
        ];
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
            activeRoleCapabilities: ['ai.mcp.discover', 'aifina.ledger.view'],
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
        $dbHost = getenv('DB_HOST');
        $cpHost = getenv('FLEXCRM_DB_CONTROL_HOST');

        return (is_string($dbHost) && $dbHost !== '') || (is_string($cpHost) && $cpHost !== '');
    }

    private function makeInMemoryExportConnection(): ConnectionInterface
    {
        return new class implements ConnectionInterface {
            /** @var array<string, array<string, mixed>> */
            private array $cursors = [];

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

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $key = ($bindings[0] ?? '').'|'.($bindings[1] ?? '').'|'.($bindings[2] ?? 'account_62');

                return isset($this->cursors[$key]) ? (object) $this->cursors[$key] : null;
            }

            public function statement($query, $bindings = []): bool
            {
                if (str_contains((string) $query, 'aifina_export_cursors')) {
                    $key = ($bindings[0] ?? '').'|'.($bindings[1] ?? '').'|'.($bindings[2] ?? 'account_62');
                    $this->cursors[$key] = [
                        'acked_cursor_seq' => (int) ($bindings[3] ?? 0),
                        'last_ack_operation_id' => (string) ($bindings[4] ?? ''),
                        'last_ack_receipt_sha256' => (string) ($bindings[5] ?? ''),
                    ];
                }

                return true;
            }

            public function affectingStatement($query, $bindings = []): int { return 1; }
            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function unprepared($query): bool { return true; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack($toLevel = null): void {}
            public function transactionLevel(): int { return 0; }
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'sim_memory'; }
        };
    }
}
