<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Entities;

use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use InvalidArgumentException;

/**
 * Immutable domain entity for a scoped role assignment in `access.acc_role_assignments` (`ADR-N18`).
 *
 * @phpstan-import-type RoleAssignmentRecord from RoleAssignmentRepository
 */
final readonly class RoleAssignment
{
    public const string SCOPE_ACCOUNT = 'account';
    public const string SCOPE_COMPANY = 'company';
    public const string SCOPE_DEPARTMENT_SUBTREE = 'department_subtree';
    public const string SCOPE_PROJECT = 'project';
    public const string SCOPE_PIPELINE = 'pipeline';
    public const string SCOPE_RESOURCE = 'resource';
    public const string SCOPE_OWN = 'own';

    /** @var list<string> */
    public const array VALID_SCOPE_KINDS = [
        self::SCOPE_ACCOUNT,
        self::SCOPE_COMPANY,
        self::SCOPE_DEPARTMENT_SUBTREE,
        self::SCOPE_PROJECT,
        self::SCOPE_PIPELINE,
        self::SCOPE_RESOURCE,
        self::SCOPE_OWN,
    ];

    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*\z/';

    /**
     * @param ?list<string> $allowedStageIds
     */
    public function __construct(
        public string $accountId,
        public string $id,
        public string $userId,
        public string $roleId,
        public string $scopeKind,
        public ?string $scopeCompanyId = null,
        public ?string $scopeLtree = null,
        public ?string $resourceRef = null,
        public ?array $allowedStageIds = null,
        public bool $isActive = true,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if ($accountId === '' || $id === '' || $userId === '' || $roleId === '') {
            throw new InvalidArgumentException('RoleAssignment requires non-empty accountId, id, userId, and roleId.');
        }

        if (!in_array($scopeKind, self::VALID_SCOPE_KINDS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported assignment scope_kind "%s".', $scopeKind));
        }

        if ($scopeKind === self::SCOPE_COMPANY && ($scopeCompanyId === null || $scopeCompanyId === '')) {
            throw new InvalidArgumentException('Company-scoped assignment requires scopeCompanyId.');
        }

        if ($scopeKind === self::SCOPE_DEPARTMENT_SUBTREE) {
            if ($scopeCompanyId === null || $scopeCompanyId === '') {
                throw new InvalidArgumentException('Department-subtree assignment requires scopeCompanyId.');
            }
            if ($scopeLtree === null || preg_match(self::LTREE_PATTERN, $scopeLtree) !== 1) {
                throw new InvalidArgumentException('Department-subtree assignment requires a valid ltree path.');
            }
        } elseif ($scopeLtree !== null && preg_match(self::LTREE_PATTERN, $scopeLtree) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ltree path "%s".', $scopeLtree));
        }

        if (in_array($scopeKind, [self::SCOPE_PROJECT, self::SCOPE_PIPELINE, self::SCOPE_RESOURCE], true)
            && ($resourceRef === null || trim($resourceRef) === '')) {
            throw new InvalidArgumentException(sprintf('Scope kind "%s" requires a non-empty resourceRef.', $scopeKind));
        }
    }

    /**
     * @param RoleAssignmentRecord $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            accountId: $record['account_id'],
            id: $record['id'],
            userId: $record['user_id'],
            roleId: $record['role_id'],
            scopeKind: $record['scope_kind'],
            scopeCompanyId: $record['scope_company_id'],
            scopeLtree: $record['scope_ltree'],
            resourceRef: $record['resource_ref'],
            allowedStageIds: $record['allowed_stage_ids'],
            isActive: $record['is_active'],
            createdAt: $record['created_at'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return RoleAssignmentRecord
     */
    public function toRecord(): array
    {
        return [
            'account_id' => $this->accountId,
            'id' => $this->id,
            'user_id' => $this->userId,
            'role_id' => $this->roleId,
            'scope_kind' => $this->scopeKind,
            'scope_company_id' => $this->scopeCompanyId,
            'scope_ltree' => $this->scopeLtree,
            'resource_ref' => $this->resourceRef,
            'allowed_stage_ids' => $this->allowedStageIds,
            'is_active' => $this->isActive,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    public function allowsStage(string $stageId): bool
    {
        if ($this->allowedStageIds === null) {
            return true;
        }

        return in_array($stageId, $this->allowedStageIds, true);
    }
}
