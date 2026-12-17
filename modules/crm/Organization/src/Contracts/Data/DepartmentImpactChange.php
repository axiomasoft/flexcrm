<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Data;

/** Server-owned states after the Organization writer validates company, users and tree. */
final readonly class DepartmentImpactChange
{
    /**
     * @param list<array{id:string,path:string,head_user_id:?string,version:int}> $beforeDepartments
     * @param list<array{id:string,path:string,head_user_id:?string,version:int}> $afterDepartments
     * @param list<array{department_id:string,user_id:string,role:string,is_primary:bool}> $beforeMemberships
     * @param list<array{department_id:string,user_id:string,role:string,is_primary:bool}> $afterMemberships
     * @param list<string> $userIds Users affected by this change, including users with no remaining membership
     */
    public function __construct(
        public string $companyId,
        public string $change,
        public int $orgEpoch,
        public array $beforeDepartments,
        public array $afterDepartments,
        public array $beforeMemberships,
        public array $afterMemberships,
        public array $userIds,
    ) {}

    /** @return list<string> Only changed nodes and memberships, excluding unchanged parents and other memberships. */
    public function affectedDepartmentIds(): array
    {
        [$before, $after] = $this->versions();
        $ids = [];
        foreach ([$before, $after] as $i => $state) {
            $other = $i === 0 ? $after : $before;
            foreach ($state as $department => $facts) {
                if (($other[$department] ?? null) !== $facts) {
                    $ids[$department] = true;
                }
            }
        }
        ksort($ids, SORT_STRING);

        return array_keys($ids);
    }

    /** Normalize only the server-side change facts. Extra row fields never enter the confirmation. */
    public function versions(): array
    {
        $state = static function (array $nodes, array $members): array {
            $rows = [];
            foreach ($nodes as $node) {
                $rows[$node['id']] = [$node['version'], $node['path'], $node['head_user_id'], []];
            }
            foreach ($members as $member) {
                $rows[$member['department_id']][3][$member['user_id']] = [$member['role'], $member['is_primary']];
            }
            foreach ($rows as $id => $facts) {
                ksort($rows[$id][3], SORT_STRING);
            }

            return $rows;
        };

        return [$state($this->beforeDepartments, $this->beforeMemberships), $state($this->afterDepartments, $this->afterMemberships)];
    }
}
