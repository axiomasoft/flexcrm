<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Zero-Lag batch ACL evaluation for up to 40 RAG chunks/nodes (`files.acl.evaluate_batch`, Wire #14 / 13+).
 */
#[Operation(
    id: 'files.acl.evaluate_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Zero-Lag batch ACL evaluation for up to 40 RAG chunks per request.',
)]
#[ExposeWire(
    path: '/internal/v1/files/acl/evaluate-batch',
    allowedCallers: ['ai', 'crm', 'messenger', 'feed'],
    mutation: false,
)]
#[RequiresPermission('wire.files.evaluate_acl')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EvaluateFilesAclBatchQuery
{
    public const int MAX_BATCH_SIZE = 40;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array ALLOWED_ABILITIES = ['view', 'download', 'edit'];

    /**
     * @param ?Closure(): string $aclLsnResolver
     * @param ?Closure(string, string, list<string>, OperationContext): array<string, list<string>> $mirrorUrnLookup
     * @param ?Closure(string, string, string, OperationContext): list<string> $actorMembershipUrnResolver
     */
    public function __construct(
        private NodeRepository $nodes,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private ?Closure $aclLsnResolver = null,
        private ?Closure $mirrorUrnLookup = null,
        private ?Closure $actorMembershipUrnResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(EvaluateFilesAclBatchInput $input, OperationContext $ctx): EvaluateFilesAclBatchOutput
    {
        if ($ctx->isExpired((int) hrtime(true))) {
            throw DocumentVaultProblems::fromCode('deadline_exceeded', 504, retryable: true, detail: 'Operation deadline expired.');
        }

        $count = count($input->nodeIds);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode(
                'invalid_batch_size',
                422,
                detail: sprintf('RAG ACL batch size %d must be between 1 and %d.', $count, self::MAX_BATCH_SIZE),
            );
        }

        if (! in_array($input->ability, self::ALLOWED_ABILITIES, true)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: sprintf('Unsupported ACL ability "%s".', $input->ability));
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        if ($input->expectedAccountId !== null && strtolower($input->expectedAccountId) !== strtolower($ctx->accountId->value)) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Expected account_id mismatches verified OperationContext.');
        }
        if ($input->expectedCompanyId !== null && strtolower($input->expectedCompanyId) !== strtolower($companyId)) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Expected company_id mismatches verified OperationContext.');
        }

        $normalizedIds = [];
        foreach ($input->nodeIds as $rawId) {
            if (! is_string($rawId) || preg_match(self::UUID_PATTERN, $rawId) !== 1) {
                throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'All node_ids must be valid UUIDs.');
            }
            $normalizedIds[] = strtolower($rawId);
        }
        $uniqueIds = array_values(array_unique($normalizedIds));

        $found = $this->nodes->findManyByIds($ctx->accountId->value, $companyId, $uniqueIds);
        foreach ($found as $row) {
            $rowAccount = isset($row['account_id']) ? strtolower((string) $row['account_id']) : null;
            if ($rowAccount !== null && $rowAccount !== strtolower($ctx->accountId->value)) {
                throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Cross-account node detected during ACL batch evaluation.');
            }
        }

        $readable = $this->guard->filterReadable($found, $ctx, $input->ability);
        $allowedById = [];
        foreach ($readable as $row) {
            $id = strtolower((string) ($row['id'] ?? $row['node_id'] ?? ''));
            if ($id !== '') {
                $allowedById[$id] = true;
            }
        }

        // Optional Principal-Group URN mirror intersection for entity-bound nodes
        if ($this->mirrorUrnLookup !== null && $allowedById !== []) {
            $actorPrincipalUrns = $this->actorPrincipalUrns($ctx, $companyId);
            $nodeMirrors = ($this->mirrorUrnLookup)($ctx->accountId->value, $companyId, array_keys($allowedById), $ctx);
            foreach ($nodeMirrors as $nodeId => $requiredUrns) {
                $lowerId = strtolower($nodeId);
                if ($requiredUrns !== [] && ! self::matchesMirrorUrns($actorPrincipalUrns, $requiredUrns)) {
                    unset($allowedById[$lowerId]);
                }
            }
        }

        $allowedIds = [];
        foreach ($uniqueIds as $id) {
            if (isset($allowedById[$id])) {
                $allowedIds[] = $id;
            }
        }

        $aclLsn = $this->aclLsnResolver !== null ? ($this->aclLsnResolver)() : '0/00000001';
        if (preg_match('/\A[0-9A-Fa-f]{1,8}\/[0-9A-Fa-f]{1,8}\z/', $aclLsn) !== 1) {
            $aclLsn = '0/00000001';
        }

        return new EvaluateFilesAclBatchOutput($allowedIds, $aclLsn);
    }

    /**
     * @return list<string>
     */
    private function actorPrincipalUrns(OperationContext $ctx, string $companyId): array
    {
        $urns = ['urn:flex:org:user:'.strtolower($ctx->actorUserId->value)];
        if ($ctx->orgScopeLtree !== null) {
            $ltree = strtolower($ctx->orgScopeLtree);
            $urns[] = 'urn:flex:org:dept:'.$ltree;
            $urns[] = 'urn:flex:org:dept:'.$ltree.':*';
        }
        if ($ctx->activeRoleId !== null) {
            $urns[] = 'urn:flex:acc:role:'.strtolower($ctx->activeRoleId->value);
        }
        if ($this->actorMembershipUrnResolver !== null) {
            foreach (($this->actorMembershipUrnResolver)($ctx->accountId->value, $companyId, $ctx->actorUserId->value, $ctx) as $urn) {
                $normalized = strtolower(trim((string) $urn));
                if ($normalized !== '') {
                    $urns[] = $normalized;
                }
            }
        }

        return array_values(array_unique($urns));
    }

    /**
     * @param list<string> $actorUrns
     * @param list<string> $requiredUrns
     */
    private static function matchesMirrorUrns(array $actorUrns, array $requiredUrns): bool
    {
        foreach ($requiredUrns as $rawRequired) {
            $required = strtolower(trim((string) $rawRequired));
            if ($required === '') {
                continue;
            }
            if (in_array($required, $actorUrns, true)) {
                return true;
            }
            if (str_ends_with($required, ':*')) {
                $prefix = substr($required, 0, -2);
                foreach ($actorUrns as $actorUrn) {
                    if ($actorUrn === $prefix
                        || str_starts_with($actorUrn, $prefix.':')
                        || (str_starts_with($prefix, 'urn:flex:org:dept:') && str_starts_with($actorUrn, $prefix.'.'))) {
                        return true;
                    }
                }
            }
            foreach ($actorUrns as $actorUrn) {
                if (str_ends_with($actorUrn, ':*')) {
                    $actorPrefix = substr($actorUrn, 0, -2);
                    if ($required === $actorPrefix || str_starts_with($required, $actorPrefix.':')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}

final readonly class EvaluateFilesAclBatchInput
{
    /**
     * @param list<string> $nodeIds
     */
    public function __construct(
        public array $nodeIds,
        public string $ability = 'view',
        public ?string $expectedAccountId = null,
        public ?string $expectedCompanyId = null,
    ) {}
}

final readonly class EvaluateFilesAclBatchOutput
{
    /**
     * @param list<string> $allowedIds
     */
    public function __construct(
        public array $allowedIds,
        public string $aclLsn,
    ) {}
}
