<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Guards;

use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Operations\OperationContext;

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
                enabled: true,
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
        $merged = $drive !== null ? ['drive_profile' => $drive['drive_profile'] ?? ($node['drive_profile'] ?? self::PROFILE_ENTITY)] + $node : $node;

        if ($drive !== null) {
            $this->assertPersonalDriveIsolation($drive, $ctx, $node['linked_entity_type'] ?? null);
        }

        if (! $this->isReadable($merged, $ctx, $this->enumerator->principalKeys($ctx), $ability)) {
            throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'Actor lacks access to the requested node.');
        }
    }

    /**
     * Rejects direct links/downloads from CRM/task entities to a PersonalDrive (`403 files.access_denied`).
     *
     * @param array<string, mixed> $drive
     */
    public function assertPersonalDriveIsolation(
        array $drive,
        OperationContext $ctx,
        ?string $referrerEntityType = null,
        bool $custodianRead = false,
    ): void {
        $profile = strtolower((string) ($drive['drive_profile'] ?? $drive['profile'] ?? self::PROFILE_ENTITY));
        if (! in_array($profile, ['personal', self::PROFILE_PERSONAL], true)) {
            return;
        }

        if ($referrerEntityType !== null && ! str_starts_with($referrerEntityType, 'org.user')) {
            throw DocumentVaultProblems::fromCode(
                'access_denied',
                403,
                detail: 'Direct CRM or task references to PersonalDrive are forbidden; promote the node first.',
            );
        }

        $ownerUserId = (string) ($drive['owner_user_id'] ?? $drive['entity_id'] ?? '');
        $isOwner = $ownerUserId !== '' && hash_equals(strtolower($ownerUserId), strtolower($ctx->actorUserId->value));
        $isCustodian = $custodianRead || $ctx->companyMode === 'system' || $ctx->hasLicensedAppSlot('addon:compliance_archive');

        if (! $isOwner && ! $isCustodian) {
            throw DocumentVaultProblems::fromCode(
                'access_denied',
                403,
                detail: 'PersonalDrive is accessible only to its owner or authorized custodian.',
            );
        }
    }

    /**
     * @param array<string, mixed> $drive
     */
    public function assertCanWriteDrive(array $drive, OperationContext $ctx): void
    {
        $this->assertTenantBinding($drive, $ctx);
        $this->assertPersonalDriveIsolation($drive, $ctx);

        if (($drive['archived'] ?? false) === true || ($drive['status'] ?? 'active') === 'archived') {
            throw DocumentVaultProblems::fromCode('entity_archived', 409, detail: 'Target drive entity is archived.');
        }

        if (($drive['frozen'] ?? false) === true) {
            throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'Frozen offboarded PersonalDrive rejects writes.');
        }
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

        if (($node['trashed_at'] ?? null) !== null) {
            return false;
        }

        $profile = strtolower((string) ($node['drive_profile'] ?? $node['profile'] ?? self::PROFILE_ENTITY));
        if (in_array($profile, ['personal', self::PROFILE_PERSONAL], true)) {
            $ownerId = strtolower((string) ($node['owner_user_id'] ?? $node['created_by_user_id'] ?? ''));
            $custodian = ($node['custodian_read'] ?? false) === true && $ctx->hasLicensedAppSlot('addon:compliance_archive');
            if ($ownerId === '' || ($ownerId !== strtolower($ctx->actorUserId->value) && ! $custodian)) {
                return false;
            }
        }

        if (($node['is_shortcut'] ?? false) === true && isset($node['crm_allowed_actions']) && is_array($node['crm_allowed_actions'])) {
            if (! in_array($ability, $node['crm_allowed_actions'], true)) {
                return false;
            }
        }

        if (isset($node['readable_by']) && is_array($node['readable_by'])) {
            if (array_intersect($principalKeys, $node['readable_by']) === []
                && ! in_array(strtolower($ctx->actorUserId->value), array_map('strtolower', $node['readable_by']), true)) {
                return false;
            }
        }

        if (isset($node['allowed_actions']) && is_array($node['allowed_actions'])) {
            return in_array($ability, $node['allowed_actions'], true);
        }

        return true;
    }

    private function isCompanyVisible(string $companyId, OperationContext $ctx): bool
    {
        if ($ctx->companyMode === 'system') {
            return true;
        }

        foreach ($ctx->visibleCompanyIds as $visible) {
            if (strtolower($visible) === $companyId) {
                return true;
            }
        }

        return $ctx->activeCompanyId !== null && strtolower($ctx->activeCompanyId->value) === $companyId;
    }
}
