<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Guards;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Operations\OperationContext;
use LogicException;

/**
 * Enumerates canonical ACL subject tokens, Principal-Group URNs (`CF-16`), and
 * 152-FZ data-subject blob/node targets via GIN `files.blob_pointers.subject_person_ids`.
 */
final readonly class FlexCrmSubjectEnumerator
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private ?SubjectDirectory $directory = null,
        private ?ErasureJobRepository $erasureJobs = null,
    ) {}

    /**
     * Finds all Vault blob pointers and linked nodes referencing `$subjectPersonId`
     * via the GIN index on `files.blob_pointers.subject_person_ids`.
     *
     * @return list<array{target_type: string, target_id: string, company_id?: string, node_id?: ?string}>
     */
    #[\NoDiscard]
    public function enumerateDataSubjectTargets(
        string $accountId,
        string $subjectPersonId,
        ?ErasureJobRepository $erasureJobs = null,
    ): array {
        if (preg_match(self::UUID_PATTERN, $accountId) !== 1
            || preg_match(self::UUID_PATTERN, $subjectPersonId) !== 1) {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'Valid accountId and subjectPersonId UUIDs are required for subject enumeration.',
            );
        }

        $repository = $erasureJobs ?? $this->erasureJobs
            ?? throw new LogicException('An erasure job repository is required to enumerate data subject targets.');

        return $repository->findSubjectTargets($accountId, $subjectPersonId);
    }

    /**
     * @return list<array{kind: string, id: string}>
     */
    #[\NoDiscard]
    public function enumerate(OperationContext $ctx): array
    {
        $subjects = [
            ['kind' => 'org_user', 'id' => $ctx->actorUserId->value],
        ];

        if ($ctx->activeRoleId !== null) {
            $subjects[] = ['kind' => 'acc_role', 'id' => $ctx->activeRoleId->value];
        }

        if ($ctx->activeCompanyId !== null) {
            $subjects[] = ['kind' => 'org_company', 'id' => $ctx->activeCompanyId->value];
        }

        if ($ctx->orgScopeLtree !== null) {
            $subjects[] = ['kind' => 'principal_urn', 'id' => 'urn:flex:org:dept:'.$ctx->orgScopeLtree];
        }

        if ($this->directory !== null && $ctx->activeCompanyId !== null && $ctx->activeRoleId !== null) {
            $departments = $this->directory->departments(
                $ctx->activeCompanyId->value,
                $ctx->actorUserId->value,
                $ctx->activeRoleId->value,
            );
            if (is_array($departments)) {
                foreach ($departments as $departmentId) {
                    $subjects[] = ['kind' => 'org_department', 'id' => $departmentId];
                }
            }
        }

        return $subjects;
    }

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public function principalKeys(OperationContext $ctx): array
    {
        $keys = [];
        foreach ($this->enumerate($ctx) as $subject) {
            $keys[] = $subject['kind'].':'.$subject['id'];
        }

        return array_values(array_unique($keys));
    }
}
