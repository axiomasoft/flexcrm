<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Ensures an entity drive exists (`Wire #5`, `files.drives.ensure_entity_drive`, MCP `files_ensure_entity_drive`).
 *
 * Supports all 4 canonical DriveProfiles (`CompanyDrive`, `PersonalDrive`, `ProjectDrive`, `EntityDrive`),
 * deterministic UUIDv5 provisioning for `ProjectDrive` with default subfolders and `urn:flex:project:{id}:guest`
 * support, and idempotent `ON CONFLICT` persistence (`<= 8 ms`).
 */
#[Operation(
    id: 'files.drives.ensure_entity_drive',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Idempotently ensure an entity drive exists for Company/Personal/Project/Entity DriveProfile.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/drives/ensure-entity')]
#[ExposeWire(
    path: '/internal/v1/files/drives/ensure-entity-drive',
    allowedCallers: ['central', 'crm', 'messenger', 'feed', 'files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_ensure_entity_drive',
    description: 'Ensure an entity drive exists for the specified DriveProfile and entity.',
    idempotentHint: true,
)]
#[RequiresPermission('files.drive.ensure')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class EnsureEntityDriveAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    public const string DRIVE_NS = '018f1500-0000-7000-8000-00000000d417';
    public const string ROOT_NS = '018f1500-0000-7000-8000-00000000f007';

    public function __construct(
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(EnsureEntityDriveInput $input, OperationContext $ctx): EnsureEntityDriveOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->entityId) !== 1 || trim($input->entityType) === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid entityType and entityId UUID are required.');
        }

        if ($input->entityArchived) {
            throw DocumentVaultProblems::fromCode('entity_archived', 409, detail: 'Cannot ensure drive for an archived entity.');
        }

        if ($input->entityType === 'projects.project' && $input->profile === 'crm_entity') {
            $this->guard->requireProjectProvisioner($ctx, $input->profile);
        }
        $profile = $this->guard->resolveProfile($input->profile);

        if ($profile->profileCode === FlexCrmDrivePermissionGuard::PROFILE_PERSONAL) {
            if (! hash_equals(strtolower($input->entityId), strtolower($ctx->actorUserId->value))
                && $ctx->companyMode !== 'system') {
                throw DocumentVaultProblems::fromCode(
                    'access_denied',
                    403,
                    detail: 'PersonalDrive can only be provisioned for the authenticated actor.',
                );
            }
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $seedInput = $ctx->accountId->value.':'.$companyId.':'.$profile->profileCode.':'.$input->entityType.':'.strtolower($input->entityId);
        $deterministicDriveId = self::uuidV5(self::DRIVE_NS, $seedInput);
        $deterministicRootId = self::uuidV5(self::ROOT_NS, $seedInput);

        $seedFolders = $input->seedFolders !== []
            ? array_values(array_unique($input->seedFolders))
            : $profile->defaultSubfolders;

        $principalUrns = $input->principalUrns;
        if ($profile->profileCode === FlexCrmDrivePermissionGuard::PROFILE_COMPANY && $ctx->orgScopeLtree !== null) {
            $deptUrn = 'urn:flex:org:dept:'.$ctx->orgScopeLtree;
            if (! in_array($deptUrn, $principalUrns, true)) {
                $principalUrns[] = $deptUrn;
            }
        }
        if ($profile->profileCode === FlexCrmDrivePermissionGuard::PROFILE_PROJECT) {
            $guestUrn = 'urn:flex:project:'.strtolower($input->entityId).':guest';
            if ($input->includeGuestAccess && ! in_array($guestUrn, $principalUrns, true)) {
                $principalUrns[] = $guestUrn;
            }
        }

        $jcsFingerprint = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'profile' => $profile->profileCode,
            'entity_type' => $input->entityType,
            'entity_id' => strtolower($input->entityId),
            'seed_folders' => $seedFolders,
        ]))->value;

        $row = $this->drives->ensureEntityDrive(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            profileCode: $profile->profileCode,
            entityType: $input->entityType,
            entityId: strtolower($input->entityId),
            deterministicDriveId: $deterministicDriveId,
            rootFolderId: $deterministicRootId,
            seedFolders: $seedFolders,
            principalUrns: array_values(array_unique($principalUrns)),
            aclSeq: max(1, $input->aclSeq),
        );

        foreach (['drive_id', 'root_node_id'] as $field) {
            if (!is_string($row[$field] ?? null) || preg_match(self::UUID_PATTERN, $row[$field]) !== 1) {
                throw DocumentVaultProblems::fromCode('drive_receipt_incomplete', 503, true);
            }
        }

        return new EnsureEntityDriveOutput(
            driveId: $row['drive_id'],
            rootNodeId: $row['root_node_id'],
            profileCode: $profile->profileCode,
            seedFolders: $seedFolders,
            jcsDigest: $jcsFingerprint,
            outboxEvent: 'files.drive.ensured.v1',
        );
    }

    public static function uuidV5(string $namespaceUuid, string $name): string
    {
        $hex = str_replace('-', '', $namespaceUuid);
        $nsBytes = hex2bin($hex);
        if ($nsBytes === false || strlen($nsBytes) !== 16) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid UUIDv5 namespace.');
        }

        $hash = sha1($nsBytes.$name, true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

final readonly class EnsureEntityDriveInput
{
    /**
     * @param list<string> $seedFolders
     * @param list<string> $principalUrns
     */
    public function __construct(
        public string $profile,
        public string $entityType,
        public string $entityId,
        public array $seedFolders = [],
        public array $principalUrns = [],
        public int $aclSeq = 1,
        public bool $entityArchived = false,
        public bool $includeGuestAccess = false,
    ) {}
}

final readonly class EnsureEntityDriveOutput
{
    /**
     * @param list<string> $seedFolders
     */
    public function __construct(
        public string $driveId,
        public string $rootNodeId,
        public string $profileCode,
        public array $seedFolders,
        public string $jcsDigest,
        public string $outboxEvent,
    ) {}
}
