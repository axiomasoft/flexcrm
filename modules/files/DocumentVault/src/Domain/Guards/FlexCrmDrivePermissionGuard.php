<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Guards;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

/**
 * Domain permission, DriveProfile (`CompanyDrive`, `PersonalDrive`, `ProjectDrive`, `EntityDrive`),
 * and PersonalDrive isolation guard (`ADR-N12`, `CF-16`).
 */
final readonly class FlexCrmDrivePermissionGuard
{
    public const string PROFILE_COMPANY = 'company_drive';
    public const string PROFILE_PERSONAL = 'personal_drive';
    public const string PROFILE_PROJECT = 'project_drive';
    public const string PROFILE_ENTITY = 'entity_drive';

    /** @var list<string> */
    public const array PROJECT_DEFAULT_SUBFOLDERS = [
        'Документы',
        'Таблицы',
        'Материалы задач',
        'Внешний доступ',
    ];

    /** @var array<string, string> */
    private const array PROFILE_ALIASES = [
        'company' => self::PROFILE_COMPANY,
        'company_drive' => self::PROFILE_COMPANY,
        'personal' => self::PROFILE_PERSONAL,
        'personal_drive' => self::PROFILE_PERSONAL,
        'project' => self::PROFILE_PROJECT,
        'project_drive' => self::PROFILE_PROJECT,
        'entity' => self::PROFILE_ENTITY,
        'entity_drive' => self::PROFILE_ENTITY,
        'crm_entity' => self::PROFILE_ENTITY,
        'vertical_object' => self::PROFILE_ENTITY,
    ];

    public static function requireProjectProvisioner(OperationContext $ctx, string $profile): void
    {
        if ($ctx->channel !== 'wire' || $ctx->callerCell !== 'crm' || $profile !== 'crm_entity'
            || $ctx->activeRoleId === null || $ctx->policyEpoch < 1 || $ctx->activeCompanyId === null
            || $ctx->visibleCompanyIds !== [$ctx->activeCompanyId->value]) {
            throw DocumentVaultProblems::fromCode('access_denied', 403);
        }
    }

    public function __construct(private FlexCrmSubjectEnumerator $enumerator = new FlexCrmSubjectEnumerator()) {}

    #[\NoDiscard]
    public function resolveProfile(string $rawProfile): DriveProfile
    {
        $normalized = self::PROFILE_ALIASES[strtolower(trim($rawProfile))] ?? null;
        if ($normalized === null) {
            throw DocumentVaultProblems::fromCode(
                'unknown_drive_profile',
                422,
                detail: sprintf('Unknown DriveProfile "%s".', $rawProfile),
            );
        }

        return match ($normalized) {
            self::PROFILE_COMPANY => new DriveProfile(
                enabled: true,
                profileCode: self::PROFILE_COMPANY,
                defaultSubfolders: [],
                usesPrincipalGroupUrn: true,
            ),
            self::PROFILE_PERSONAL => new DriveProfile(
                enabled: true,
                profileCode: self::PROFILE_PERSONAL,
                defaultSubfolders: [],
                usesPrincipalGroupUrn: false,
            ),
            self::PROFILE_PROJECT => new DriveProfile(
                enabled: false,
                profileCode: self::PROFILE_PROJECT,
                defaultSubfolders: self::PROJECT_DEFAULT_SUBFOLDERS,
                usesPrincipalGroupUrn: true,
            ),
            self::PROFILE_ENTITY => new DriveProfile(
                enabled: true,
                profileCode: self::PROFILE_ENTITY,
                defaultSubfolders: [],
                usesPrincipalGroupUrn: true,
            ),
        };
    }

    /**
     * Filters candidate node records to those readable by the verified actor in {@see OperationContext}.
     * Never leaks PersonalDrive rows belonging to another user or referenced from foreign CRM/task entities.
     *
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function filterReadable(array $nodes, OperationContext $ctx, string $ability = 'view'): array
    {
        $principalKeys = $this->enumerator->principalKeys($ctx);
        $readable = [];

        foreach ($nodes as $node) {
            if ($this->isReadable($node, $ctx, $principalKeys, $ability)) {
                $readable[] = $node;
            }
        }

        return $readable;
    }

    /**
     * Verifies whether a single node is readable by `$ctx` (fails closed on tenant mismatch or PersonalDrive leak).
     *
     * @param array<string, mixed> $node
     * @param ?array<string, mixed> $drive
     */
    public function assertCanReadNode(array $node, OperationContext $ctx, ?array $drive = null, string $ability = 'view'): void
    {
        $this->assertTenantBinding($node, $ctx);
        $merged = $drive !== null ? ['drive_profile' => $drive['drive_profile'] ?? $drive['profile'] ?? $node['drive_profile'] ?? $node['profile'] ?? self::PROFILE_ENTITY] + $node : $node;

        if ($drive !== null) {
            $this->assertTenantBinding($drive, $ctx);
            $this->assertPersonalDriveIsolation($drive, $ctx, $node['linked_entity_type'] ?? null);
        }

        if (! $this->isReadable($merged, $ctx, $this->enumerator->principalKeys($ctx), $ability)) {
            throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'Actor lacks access to the requested node.');
        }
    }

    /**
     * Rejects direct links/downloads from CRM/task entities to a PersonalDrive (`403 files.access_denied`).
     * Non-owner reads require explicit custodian authorization AND frozen/offboarded state; non-owner writes are always forbidden.
     *
     * @param array<string, mixed> $drive
     */
    public function assertPersonalDriveIsolation(
        array $drive,
        OperationContext $ctx,
        ?string $referrerEntityType = null,
        bool $custodianRead = false,
        bool $isWrite = false,
    ): void {
        $profile = strtolower((string) ($drive['drive_profile'] ?? $drive['profile'] ?? self::PROFILE_ENTITY));
        if (! in_array($profile, ['personal', self::PROFILE_PERSONAL], true)) {
            return;
        }

        if ($referrerEntityType !== null && $referrerEntityType !== 'org.user') {
            throw DocumentVaultProblems::fromCode(
                'access_denied',
                403,
                detail: 'Direct CRM or task references to PersonalDrive are forbidden; promote the node first.',
            );
        }

        $ownerUserId = (string) ($drive['owner_user_id'] ?? $drive['entity_id'] ?? '');
        $isOwner = $ownerUserId !== '' && hash_equals(strtolower($ownerUserId), strtolower($ctx->actorUserId->value));
        $isFrozenOrOffboarded = ($drive['frozen'] ?? false) === true
            || ($drive['offboarded'] ?? false) === true
            || ($drive['status'] ?? '') === 'offboarded';
        $hasCustodianEntitlement = $ctx->companyMode === 'system' || $ctx->hasLicensedAppSlot('addon:compliance_archive');
        $explicitCustodianGrant = $custodianRead || (($drive['custodian_read'] ?? false) === true);
        $isAuthorizedCustodianRead = ! $isWrite && $isFrozenOrOffboarded && $explicitCustodianGrant && $hasCustodianEntitlement;

        if (! $isOwner && ! $isAuthorizedCustodianRead) {
            throw DocumentVaultProblems::fromCode(
                'access_denied',
                403,
                detail: 'PersonalDrive is accessible only to its owner or authorized custodian on a frozen/offboarded drive.',
            );
        }
    }

    /**
     * @param array<string, mixed> $drive
     */
    public function assertCanWriteDrive(array $drive, OperationContext $ctx): void
    {
        $this->assertTenantBinding($drive, $ctx);
        $this->assertPersonalDriveIsolation($drive, $ctx, isWrite: true);

        if (($drive['archived'] ?? false) === true || ($drive['status'] ?? 'active') === 'archived') {
            throw DocumentVaultProblems::fromCode('entity_archived', 409, detail: 'Target drive entity is archived.');
        }

        if (($drive['frozen'] ?? false) === true) {
            throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'Frozen offboarded PersonalDrive rejects writes.');
        }
    }

    /**
     * Verifies a two-phase HITL ConfirmationGate ticket (`at1:<payload_b64url>.<hmac_hex>`)
     * against signature, TTL (<= 300s), account/actor identity, operation ID, and RFC 8785 JCS payload digest.
     * Fails closed unless either a runtime `$verifier` or a non-empty `$signingSecret` validates the ticket.
     *
     * @param array<string, mixed> $payload
     * @param ?Closure(OperationContext, string, string, string): bool $verifier
     */
    public function assertConfirmationGate(
        OperationContext $ctx,
        string $operationId,
        array $payload,
        ?string $token,
        ?Closure $verifier = null,
        ?string $signingSecret = null,
        ?int $nowUnix = null,
    ): void {
        if ($token === null || $token === '') {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'Human confirmation gate (signed at1: ticket) is required.',
            );
        }

        $jcsDigest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalizeValue($payload))->value;

        if ($verifier !== null) {
            if (! $verifier($ctx, $operationId, $jcsDigest, $token)) {
                throw DocumentVaultProblems::fromCode(
                    'confirmation_required',
                    428,
                    detail: 'ConfirmationGate verifier rejected the confirmation ticket.',
                );
            }

            return;
        }

        if ($signingSecret === null || $signingSecret === '') {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'ConfirmationGate verifier or signing secret is required (fail closed).',
            );
        }

        if (preg_match('/\Aat1:([A-Za-z0-9_-]+)\.([0-9a-f]{64})\z/', $token, $matches) !== 1) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'Malformed ConfirmationGate ticket.',
            );
        }

        $expectedSig = hash_hmac('sha256', $matches[1], $signingSecret);
        if (! hash_equals($expectedSig, $matches[2])) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'Invalid ConfirmationGate ticket signature.',
            );
        }

        $decodedB64 = base64_decode(strtr($matches[1], '-_', '+/').str_repeat('=', (4 - strlen($matches[1]) % 4) % 4), true);
        if ($decodedB64 === false) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428, detail: 'Corrupt ConfirmationGate ticket.');
        }

        try {
            $claims = json_decode($decodedB64, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428, detail: 'Invalid ConfirmationGate ticket JSON.');
        }

        if (! is_array($claims)) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428, detail: 'Invalid ConfirmationGate claims.');
        }

        $now = $nowUnix ?? time();
        $iat = is_int($claims['iat'] ?? null) ? $claims['iat'] : null;
        $exp = is_int($claims['exp'] ?? null) ? $claims['exp'] : null;

        if ($iat === null || $exp === null || $exp < $now || ($exp - $iat) > 300 || ($exp - $iat) <= 0) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428, detail: 'ConfirmationGate ticket expired or invalid TTL.');
        }

        if (! hash_equals(strtolower($ctx->accountId->value), strtolower((string) ($claims['account_id'] ?? '')))
            || ! hash_equals(strtolower($ctx->actorUserId->value), strtolower((string) ($claims['actor_id'] ?? '')))
            || ! hash_equals($operationId, (string) ($claims['operation_id'] ?? ''))
            || ! hash_equals($jcsDigest, (string) ($claims['jcs_digest'] ?? ''))) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'ConfirmationGate ticket actor, operation, or JCS payload binding mismatch.',
            );
        }
    }

    /**
     * Issues a signed `at1:` ConfirmationGate ticket bound to actor, account, operation, JCS payload, and TTL (<= 300s).
     *
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public static function issueSignedConfirmationTicket(
        OperationContext $ctx,
        string $operationId,
        array $payload,
        string $signingSecret,
        int $ttlSeconds = 300,
        ?int $issuedAtUnix = null,
    ): string {
        $iat = $issuedAtUnix ?? time();
        $jcsDigest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalizeValue($payload))->value;
        $claimsJson = json_encode([
            'account_id' => strtolower($ctx->accountId->value),
            'actor_id' => strtolower($ctx->actorUserId->value),
            'operation_id' => $operationId,
            'jcs_digest' => $jcsDigest,
            'iat' => $iat,
            'exp' => $iat + min(300, max(1, $ttlSeconds)),
        ], JSON_THROW_ON_ERROR);

        $b64Url = rtrim(strtr(base64_encode($claimsJson), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $b64Url, $signingSecret);

        return 'at1:'.$b64Url.'.'.$sig;
    }

    /**
     * Computes effective permissions for virtual `shortcut_node` (`Project ACL ∩ CRM ACL`).
     *
     * @param list<string> $projectActions
     * @param list<string> $crmActions
     * @return list<string>
     */
    #[\NoDiscard]
    public function intersectProjectAndCrmActions(array $projectActions, array $crmActions): array
    {
        return array_values(array_intersect($projectActions, $crmActions));
    }

    /**
     * @param array<string, mixed> $record
     */
    public function assertTenantBinding(array $record, OperationContext $ctx): void
    {
        if ($this->isProject($record)) {
            throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'Project access requires a project authority.');
        }
        $recordAccount = isset($record['account_id']) ? strtolower((string) $record['account_id']) : null;
        if ($recordAccount !== null && $recordAccount !== strtolower($ctx->accountId->value)) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Account binding mismatch.');
        }

        $recordCompany = isset($record['company_id']) ? strtolower((string) $record['company_id']) : null;
        if ($recordCompany !== null && ! $this->isCompanyVisible($recordCompany, $ctx)) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Company binding mismatch.');
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string> $principalKeys
     */
    private function isReadable(array $node, OperationContext $ctx, array $principalKeys, string $ability): bool
    {
        $recordAccount = isset($node['account_id']) ? strtolower((string) $node['account_id']) : null;
        if ($recordAccount !== null && $recordAccount !== strtolower($ctx->accountId->value)) {
            return false;
        }

        $recordCompany = isset($node['company_id']) ? strtolower((string) $node['company_id']) : null;
        if ($recordCompany !== null && ! $this->isCompanyVisible($recordCompany, $ctx)) {
            return false;
        }

        if ($this->isProject($node) || ($node['trashed_at'] ?? null) !== null) {
            return false;
        }

        $profile = strtolower((string) ($node['drive_profile'] ?? $node['profile'] ?? self::PROFILE_ENTITY));
        if (in_array($profile, ['personal', self::PROFILE_PERSONAL], true)) {
            $ownerId = strtolower((string) ($node['owner_user_id'] ?? $node['created_by_user_id'] ?? ''));
            $isFrozenOrOffboarded = ($node['frozen'] ?? false) === true
                || ($node['offboarded'] ?? false) === true
                || ($node['status'] ?? '') === 'offboarded';
            $custodian = $isFrozenOrOffboarded
                && ($node['custodian_read'] ?? false) === true
                && ($ctx->companyMode === 'system' || $ctx->hasLicensedAppSlot('addon:compliance_archive'));
            if ($ownerId === '' || ($ownerId !== strtolower($ctx->actorUserId->value) && ! $custodian)) {
                return false;
            }
        }

        if (($node['is_shortcut'] ?? false) === true) {
            if (!is_array($node['crm_allowed_actions'] ?? null) || !in_array($ability, $node['crm_allowed_actions'], true)) {
                return false;
            }
        }

        if (array_key_exists('readable_by', $node)) {
            if (!is_array($node['readable_by']) || !array_all($node['readable_by'], 'is_string')) {
                return false;
            }
            if (array_intersect($principalKeys, $node['readable_by']) === []
                && ! in_array(strtolower($ctx->actorUserId->value), array_map('strtolower', $node['readable_by']), true)) {
                return false;
            }
        }

        if (array_key_exists('allowed_actions', $node)) {
            return is_array($node['allowed_actions']) && in_array($ability, $node['allowed_actions'], true);
        }

        return true;
    }

    private function isProject(array $record): bool
    {
        foreach (['drive_profile', 'profile', 'owner_type', 'entity_type'] as $key) {
            if (in_array(strtolower(trim((string) ($record[$key] ?? ''))), ['project', self::PROFILE_PROJECT, 'projects.project'], true)) {
                return true;
            }
        }

        return isset($record['project_id']);
    }

    private function isCompanyVisible(string $companyId, OperationContext $ctx): bool
    {
        return $ctx->activeCompanyId !== null && strtolower($ctx->activeCompanyId->value) === $companyId
            && in_array($companyId, $ctx->visibleCompanyIds, true);
    }
}
