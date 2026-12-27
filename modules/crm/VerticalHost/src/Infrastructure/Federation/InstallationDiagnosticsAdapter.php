<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;

/**
 * Pre-seat CRM installation diagnostics adapter (`C70b`, `Z310`).
 *
 * Implements `urn:flexcrm:crm:aifina.installation_diagnostics.v1` (`C70a`):
 * - strictly separates CRM installation diagnostics (`crm.installation_admin` + `crm.installations.diagnose`,
 *   `requiresAppSeat=false`, zero financial data, zero workspace access, zero rebind, zero effects)
 *   from every iFina workspace panel (`aifina_settings_panel`, etc.), which ALWAYS requires a personal
 *   `app:accounting` seat with zero owner bypass;
 * - rejects regular employees, foreign-company requests, payment-status / financial queries,
 *   rebind/mutation attempts, and unsupported legacy profiles fail-closed with owner contact,
 *   rights version, return parent, and `effectsCount=0`.
 */
final readonly class InstallationDiagnosticsAdapter
{
    public const string CONTRACT_VERSION = 'installation.diagnostics.v1';
    public const string ENTRY_PATH = '/api/v1/admin/installations/aifina/diagnostics';
    public const string SLOT = 'admin.installation.diagnostics';
    public const string REQUIRED_ROLE = 'crm.installation_admin';
    public const string REQUIRED_CAPABILITY = 'crm.installations.diagnose';
    public const string APP_CODE = 'axiomasoft.aifina';
    public const string APP_SLOT = 'app:accounting';
    public const string RETURN_PARENT = '/admin/installations';
    public const string EMPLOYEE_RETURN_PARENT = '/home';
    public const string ALLOWED_OPERATION = 'diagnose_installation';
    public const string DEFAULT_OWNER_CONTACT = 'owner-ops@example.invalid';
    public const string SUPPORTED_MANIFEST_SCHEMA_VERSION = '2.0';
    public const string SUPPORTED_ADAPTER_VERSION = 'v1';

    /** @var list<string> */
    private const array ALLOWED_ENVIRONMENTS = ['cloud', 'on_prem', 'staging', 'local'];

    /** @var list<string> */
    private const array ALLOWED_LIFECYCLE_STATES = ['active', 'installing', 'degraded', 'disabled', 'uninstalled'];

    /** @var list<string> */
    private const array ALLOWED_OWNER_DECISION_STATUSES = ['confirmed', 'pending', 'refused'];

    /** @var list<string> */
    private const array ALLOWED_SEAT_POOL_STATUSES = ['ready', 'no_seat_assigned', 'unknown', 'inconsistent'];

    /** @var list<string> Financial or payment-status operations strictly forbidden in diagnostics. */
    private const array FORBIDDEN_PAYMENT_OPERATIONS = [
        'payment_status',
        'get_payment_status',
        'check_payment',
        'invoices',
        'list_invoices',
        'balance',
        'get_balance',
        'counterparty_balance',
        'ledger',
        'ledger_entries',
        'reconciliation',
        'financial_session',
    ];

    /** @var list<string> Financial and secret field names forbidden anywhere in diagnostics inputs. */
    private const array FORBIDDEN_FIELD_KEYS = [
        'balanceminor',
        'balance_minor',
        'paidminor',
        'paid_minor',
        'dueminor',
        'due_minor',
        'totalgross',
        'total_gross',
        'paymentstatus',
        'payment_status',
        'invoices',
        'invoiceid',
        'invoice_id',
        'ledgerentries',
        'ledger_entries',
        'bankaccounts',
        'bank_accounts',
        'revenue',
        'amount',
        'token',
        'access_token',
        'refresh_token',
        'launch_token',
        'id_token',
        'secret',
        'client_secret',
        'webhook_secret',
        'password',
        'api_key',
        'apikey',
        'authorization',
        'grant_bearer',
        'bearer',
        'cookie',
        'private_key',
        'privatekey',
        'session_id',
        'inn',
        'kpp',
        'ogrn',
        'iban',
        'bik',
        'account_number',
        'accountnumber',
    ];

    public function __construct(
        private AiFinaFederatedModule $federatedModule = new AiFinaFederatedModule(),
    ) {}

    /**
     * Evaluates pre-seat installation diagnostics and always returns a payload conforming to
     * `urn:flexcrm:crm:aifina.installation_diagnostics.v1` (`installation_diagnostics` or `problem`).
     *
     * @param list<string> $actorRoles
     * @param list<string> $actorCapabilities
     * @param list<array<string, mixed>> $pairBindings
     * @param array<string, mixed> $installationMetadata
     * @param ?array<string, mixed> $seatPoolMetadata
     * @param ?array<string, mixed> $ownerDecision
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function diagnoseOrProblem(
        string $activeCompanyId,
        array $actorRoles,
        array $actorCapabilities,
        int $policyEpoch,
        string $permissionsVersion,
        array $installationMetadata,
        array $pairBindings,
        ?array $seatPoolMetadata = null,
        ?array $ownerDecision = null,
        string $requestedOperation = self::ALLOWED_OPERATION,
        ?string $requestedCompanyId = null,
        bool $diagnosticsOperationPresent = true,
        ?string $ownerContact = null,
        ?DateTimeImmutable $nowUtc = null,
        bool $isAccountOwner = false,
    ): array {
        $effectiveEpoch = max(1, $policyEpoch);
        $effectivePermVersion = trim($permissionsVersion) !== '' ? trim($permissionsVersion) : sprintf('p%d', $effectiveEpoch);
        $contact = $this->resolveOwnerContact($ownerContact, $ownerDecision);
        $normalizedOp = strtolower(trim($requestedOperation));

        // 1. Unsupported legacy profile lacking the separate diagnostics operation fails closed (404).
        $manifestVersion = isset($installationMetadata['manifestSchemaVersion']) && is_string($installationMetadata['manifestSchemaVersion'])
            ? trim($installationMetadata['manifestSchemaVersion'])
            : self::SUPPORTED_MANIFEST_SCHEMA_VERSION;
        $adapterVersion = isset($installationMetadata['adapterVersion']) && is_string($installationMetadata['adapterVersion'])
            ? trim($installationMetadata['adapterVersion'])
            : self::SUPPORTED_ADAPTER_VERSION;

        if (! $diagnosticsOperationPresent || $manifestVersion !== self::SUPPORTED_MANIFEST_SCHEMA_VERSION) {
            return $this->problemResponse(
                status: 404,
                code: 'installation.diagnostics.operation_unsupported',
                detail: 'Pre-seat diagnostics operation is absent on this manifest profile; contact installation owner.',
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'contact_owner',
            );
        }

        // 2. Role AND capability check: even account owners or regular employees without agreed right are denied (403).
        $hasAdminRole = in_array(self::REQUIRED_ROLE, $actorRoles, true);
        $hasDiagnoseCap = in_array(self::REQUIRED_CAPABILITY, $actorCapabilities, true);
        if (! $hasAdminRole || ! $hasDiagnoseCap) {
            // Note: `$isAccountOwner` never bypasses explicit `crm.installation_admin` + `crm.installations.diagnose`.
            unset($isAccountOwner);

            return $this->problemResponse(
                status: 403,
                code: 'installation.diagnostics.access_denied',
                detail: 'CRM installation diagnostics requires crm.installation_admin and crm.installations.diagnose.',
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::EMPLOYEE_RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'contact_owner',
            );
        }

        // 3. Cross-company access is strictly forbidden (403).
        if ($requestedCompanyId !== null && trim($requestedCompanyId) !== '') {
            if (! hash_equals(trim($activeCompanyId), trim($requestedCompanyId))) {
                return $this->problemResponse(
                    status: 403,
                    code: 'installation.diagnostics.access_denied',
                    detail: 'Foreign company diagnostics access is forbidden; existing bindings are not disclosed.',
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $effectiveEpoch,
                    returnParent: self::RETURN_PARENT,
                    ownerContact: $contact,
                    recoveryAction: 'contact_owner',
                );
            }
        }

        // 4. Reject payment status / financial queries BEFORE inspecting bindings (403).
        if (in_array($normalizedOp, self::FORBIDDEN_PAYMENT_OPERATIONS, true)) {
            return $this->problemResponse(
                status: 403,
                code: 'installation.diagnostics.payment_status_forbidden',
                detail: 'Payment status and financial fields are forbidden in pre-seat installation diagnostics.',
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'assign_seat_and_retry_workspace',
            );
        }

        // 5. Reject rebind / org-change / mutation attempts (403, read-only).
        if ($normalizedOp !== self::ALLOWED_OPERATION) {
            return $this->problemResponse(
                status: 403,
                code: 'installation.diagnostics.access_denied',
                detail: 'Pre-seat installation diagnostics is strictly read-only and does not allow rebinding or mutations.',
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'contact_owner',
            );
        }

        // 6. Reject any financial or secret keys leaked in upstream metadata (403, zero disclosure).
        $forbiddenKey = $this->findForbiddenKey($installationMetadata)
            ?? $this->findForbiddenKey($pairBindings)
            ?? ($seatPoolMetadata !== null ? $this->findForbiddenKey($seatPoolMetadata) : null)
            ?? ($ownerDecision !== null ? $this->findForbiddenKey($ownerDecision) : null);

        if ($forbiddenKey !== null) {
            return $this->problemResponse(
                status: 403,
                code: 'installation.diagnostics.financial_data_forbidden',
                detail: sprintf('Forbidden financial or credential field "%s" rejected in pre-seat installation diagnostics.', $forbiddenKey),
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'contact_owner',
            );
        }

        // 7. Reject foreign-company bindings without disclosing them (403).
        foreach ($pairBindings as $binding) {
            if (array_key_exists('company_id', $binding)) {
                $bindingCompany = is_string($binding['company_id']) ? trim($binding['company_id']) : '';
                if ($bindingCompany === '' || ! hash_equals(trim($activeCompanyId), $bindingCompany)) {
                    return $this->problemResponse(
                        status: 403,
                        code: 'installation.diagnostics.access_denied',
                        detail: 'Binding does not belong to the active company scope; refusing cross-company disclosure.',
                        permissionsVersion: $effectivePermVersion,
                        policyEpoch: $effectiveEpoch,
                        returnParent: self::RETURN_PARENT,
                        ownerContact: $contact,
                        recoveryAction: 'contact_owner',
                    );
                }
            }
        }

        $effectiveNow = ($nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $installationId = isset($installationMetadata['installationId']) && is_string($installationMetadata['installationId']) && trim($installationMetadata['installationId']) !== ''
            ? trim($installationMetadata['installationId'])
            : 'inst_unknown';
        $environment = isset($installationMetadata['environment']) && is_string($installationMetadata['environment']) && in_array($installationMetadata['environment'], self::ALLOWED_ENVIRONMENTS, true)
            ? $installationMetadata['environment']
            : 'cloud';
        $lifecycleState = isset($installationMetadata['lifecycleState']) && is_string($installationMetadata['lifecycleState']) && in_array($installationMetadata['lifecycleState'], self::ALLOWED_LIFECYCLE_STATES, true)
            ? $installationMetadata['lifecycleState']
            : 'degraded';

        $bindingCount = count($pairBindings);
        $mappingVersion = null;
        $mappingConfirmed = false;
        $assignmentEpoch = null;

        if ($bindingCount === 1) {
            $single = $pairBindings[0];
            $rawMapping = $single['mapping_version'] ?? null;
            $mappingVersion = is_string($rawMapping) && trim($rawMapping) !== '' ? trim($rawMapping) : null;
            $mappingConfirmed = ($single['mapping_confirmed'] ?? false) === true && $mappingVersion !== null;
            $rawEpoch = $single['assignment_epoch'] ?? null;
            $assignmentEpoch = is_int($rawEpoch) && $rawEpoch >= 1 ? $rawEpoch : null;
        } elseif ($bindingCount >= 2) {
            $rawMapping = $pairBindings[0]['mapping_version'] ?? null;
            $mappingVersion = is_string($rawMapping) && trim($rawMapping) !== '' ? trim($rawMapping) : null;
            $rawEpoch = $pairBindings[0]['assignment_epoch'] ?? null;
            $assignmentEpoch = is_int($rawEpoch) && $rawEpoch >= 1 ? $rawEpoch : null;
            $mappingConfirmed = false;
        }

        $seatPool = $this->buildSeatPoolSummary($seatPoolMetadata);
        $ownerDecisionSummary = $this->buildOwnerDecisionSummary($ownerDecision, $contact);

        $warnings = [];
        if ($bindingCount === 0) {
            $overallStatus = 'binding_missing';
            $recoveryAction = 'contact_owner';
            $warnings[] = 'pair_binding_missing';
        } elseif ($bindingCount >= 2) {
            $overallStatus = 'binding_ambiguous';
            $recoveryAction = 'contact_owner';
            $warnings[] = 'multiple_pair_bindings';
            if ($lifecycleState === 'active') {
                $lifecycleState = 'degraded';
            }
        } elseif (! $mappingConfirmed || $assignmentEpoch === null) {
            $overallStatus = 'mapping_unconfirmed';
            $recoveryAction = 'verify_binding_and_retry';
            $warnings[] = 'mapping_m3_unconfirmed';
        } elseif ($ownerDecisionSummary['status'] !== 'confirmed') {
            $overallStatus = 'owner_decision_pending';
            $recoveryAction = 'contact_owner';
            $warnings[] = 'owner_decision_pending';
        } elseif ($lifecycleState !== 'active' || $adapterVersion !== self::SUPPORTED_ADAPTER_VERSION) {
            $overallStatus = 'degraded';
            $recoveryAction = 'contact_owner';
            if ($adapterVersion !== self::SUPPORTED_ADAPTER_VERSION) {
                $warnings[] = 'adapter_version_unsupported';
            } else {
                $warnings[] = 'installation_not_active';
            }
        } else {
            $overallStatus = 'ready_for_seat_assignment';
            $recoveryAction = $seatPool['assignedSeatPresent'] ? 'none' : 'assign_seat_and_retry_workspace';
        }

        return [
            'contractVersion' => self::CONTRACT_VERSION,
            'kind' => 'installation_diagnostics',
            'entryPath' => self::ENTRY_PATH,
            'slot' => self::SLOT,
            'requiredRole' => self::REQUIRED_ROLE,
            'requiredCapability' => self::REQUIRED_CAPABILITY,
            'requiresAppSeat' => false,
            'workspaceRequiresAppSeat' => true,
            'containsFinancialData' => false,
            'grantsWorkspaceAccess' => false,
            'grantsTransferRights' => false,
            'allowsRebind' => false,
            'effectsCount' => 0,
            'permissionsVersion' => $effectivePermVersion,
            'policyEpoch' => $effectiveEpoch,
            'returnParent' => self::RETURN_PARENT,
            'overallStatus' => $overallStatus,
            'warnings' => array_values(array_unique($warnings)),
            'recoveryAction' => $recoveryAction,
            'installation' => [
                'installationId' => $installationId,
                'appCode' => self::APP_CODE,
                'environment' => $environment,
                'lifecycleState' => $lifecycleState,
                'manifestSchemaVersion' => $manifestVersion,
                'adapterVersion' => $adapterVersion,
                'bindingCount' => $bindingCount,
                'mappingVersion' => $mappingVersion,
                'mappingConfirmed' => $mappingConfirmed,
                'assignmentEpoch' => $assignmentEpoch,
            ],
            'seatPool' => $seatPool,
            'ownerDecision' => $ownerDecisionSummary,
            'observedAtUtc' => $effectiveNow->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Checks direct entry to the workspace panel (`aifina_settings_panel`) reusing `AiFinaFederatedModule` (`C69b`).
     *
     * Proves zero owner bypass: even `crm.installation_admin` / account owner with `aifina.settings.manage`
     * receives `403 installation.diagnostics.workspace_seat_required` until a personal `app:accounting` seat
     * is assigned and the `m3` binding is unambiguous.
     *
     * @param list<array<string, mixed>> $pairBindings
     * @param ?array<string, mixed> $seatSnapshot
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function checkWorkspacePanelEntry(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        array $pairBindings,
        ?array $seatSnapshot = null,
        ?string $permissionsVersion = null,
        ?string $ownerContact = null,
    ): array {
        $effectiveEpoch = max(1, $ctx->roleEpoch);
        $effectivePermVersion = $permissionsVersion !== null && trim($permissionsVersion) !== ''
            ? trim($permissionsVersion)
            : sprintf('p%d', $effectiveEpoch);
        $contact = trim($ownerContact ?? '') !== '' ? trim((string) $ownerContact) : self::DEFAULT_OWNER_CONTACT;

        // Explicit zero-owner-bypass guard for personal `app:accounting` seat before delegating to C69b.
        if (! in_array(self::APP_SLOT, $ctx->assignedAppSlots, true)) {
            return $this->problemResponse(
                status: 403,
                code: 'installation.diagnostics.workspace_seat_required',
                detail: 'Workspace panel requires a personal app:accounting seat in every version (zero owner bypass).',
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'assign_seat_and_retry_workspace',
            );
        }

        try {
            return $this->federatedModule->resolveConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: $pairBindings,
                seatSnapshot: $seatSnapshot,
                permissionsVersion: $effectivePermVersion,
            );
        } catch (DomainProblem $problem) {
            $mappedCode = match ($problem->errorCode) {
                'aifina.connection_pair_ambiguous' => 'installation.diagnostics.pair_ambiguous',
                'aifina.connection_pair_missing' => 'installation.diagnostics.pair_missing',
                default => 'installation.diagnostics.access_denied',
            };
            $status = in_array($problem->httpStatus(), [403, 404, 409, 422, 503], true)
                ? $problem->httpStatus()
                : 403;

            return $this->problemResponse(
                status: $status,
                code: $mappedCode,
                detail: $problem->getMessage(),
                permissionsVersion: $effectivePermVersion,
                policyEpoch: $effectiveEpoch,
                returnParent: self::RETURN_PARENT,
                ownerContact: $contact,
                recoveryAction: 'contact_owner',
            );
        }
    }

    /**
     * @param ?array<string, mixed> $seatPoolMetadata
     * @return array{
     *   appSlot: 'app:accounting',
     *   status: string,
     *   assignedSeatPresent: bool,
     *   poolConsistent: ?bool
     * }
     */
    private function buildSeatPoolSummary(?array $seatPoolMetadata): array
    {
        if ($seatPoolMetadata === null) {
            return [
                'appSlot' => self::APP_SLOT,
                'status' => 'unknown',
                'assignedSeatPresent' => false,
                'poolConsistent' => null,
            ];
        }

        $assigned = ($seatPoolMetadata['assignedSeatPresent'] ?? false) === true;
        $consistent = isset($seatPoolMetadata['poolConsistent']) && is_bool($seatPoolMetadata['poolConsistent'])
            ? $seatPoolMetadata['poolConsistent']
            : null;
        $rawStatus = isset($seatPoolMetadata['status']) && is_string($seatPoolMetadata['status'])
            ? trim($seatPoolMetadata['status'])
            : '';

        if (in_array($rawStatus, self::ALLOWED_SEAT_POOL_STATUSES, true)) {
            $status = $rawStatus;
        } elseif ($consistent === false) {
            $status = 'inconsistent';
        } elseif ($assigned) {
            $status = 'ready';
        } else {
            $status = 'no_seat_assigned';
        }

        return [
            'appSlot' => self::APP_SLOT,
            'status' => $status,
            'assignedSeatPresent' => $assigned,
            'poolConsistent' => $consistent,
        ];
    }

    /**
     * @param ?array<string, mixed> $ownerDecision
     * @return array{
     *   status: string,
     *   ownerContact: ?string,
     *   decidedAtUtc: ?string
     * }
     */
    private function buildOwnerDecisionSummary(?array $ownerDecision, string $fallbackContact): array
    {
        if ($ownerDecision === null) {
            return [
                'status' => 'pending',
                'ownerContact' => $fallbackContact,
                'decidedAtUtc' => null,
            ];
        }

        $rawStatus = isset($ownerDecision['status']) && is_string($ownerDecision['status'])
            ? trim($ownerDecision['status'])
            : 'pending';
        $status = in_array($rawStatus, self::ALLOWED_OWNER_DECISION_STATUSES, true)
            ? $rawStatus
            : 'pending';
        $decidedAt = isset($ownerDecision['decidedAtUtc']) && is_string($ownerDecision['decidedAtUtc']) && trim($ownerDecision['decidedAtUtc']) !== ''
            ? trim($ownerDecision['decidedAtUtc'])
            : null;

        // Never claim confirmed decision without an explicit timestamp.
        if ($status === 'confirmed' && $decidedAt === null) {
            $status = 'pending';
        }

        return [
            'status' => $status,
            'ownerContact' => $fallbackContact,
            'decidedAtUtc' => $decidedAt,
        ];
    }

    /**
     * @param ?array<string, mixed> $ownerDecision
     */
    private function resolveOwnerContact(?string $ownerContact, ?array $ownerDecision): string
    {
        if ($ownerContact !== null && trim($ownerContact) !== '') {
            return trim($ownerContact);
        }
        if (isset($ownerDecision['ownerContact']) && is_string($ownerDecision['ownerContact']) && trim($ownerDecision['ownerContact']) !== '') {
            return trim($ownerDecision['ownerContact']);
        }

        return self::DEFAULT_OWNER_CONTACT;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function findForbiddenKey(array $data): ?string
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower(trim($key)), self::FORBIDDEN_FIELD_KEYS, true)) {
                return $key;
            }
            if (is_array($value)) {
                $nested = $this->findForbiddenKey($value);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function problemResponse(
        int $status,
        string $code,
        string $detail,
        string $permissionsVersion,
        int $policyEpoch,
        string $returnParent,
        ?string $ownerContact,
        string $recoveryAction,
    ): array {
        return [
            'contractVersion' => self::CONTRACT_VERSION,
            'kind' => 'problem',
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'permissionsVersion' => $permissionsVersion,
            'policyEpoch' => $policyEpoch,
            'returnParent' => $returnParent,
            'ownerContact' => $ownerContact,
            'recoveryAction' => $recoveryAction,
            'workspaceRequiresAppSeat' => true,
            'containsFinancialData' => false,
            'effectsCount' => 0,
        ];
    }
}
