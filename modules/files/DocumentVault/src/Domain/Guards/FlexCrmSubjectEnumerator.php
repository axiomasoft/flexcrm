<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Guards;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Enumerates canonical ACL subject tokens and Principal-Group URNs (`CF-16`) for an {@see OperationContext}.
 */
final readonly class FlexCrmSubjectEnumerator
{
    public function __construct(private ?SubjectDirectory $directory = null) {}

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
