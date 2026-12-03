<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Approval;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final readonly class ApprovalSpec
{
    private function __construct(
        public string $topology,
        public int $quorum,
        public int $total,
        public array $approvers,
        public bool $forbidSelf,
        public bool $allowDelegation,
        public string $rework,
        public ?int $slaSeconds,
    ) {}

    /** @param callable(string): bool $roleExists */
    public static function parse(array $node, callable $roleExists): self
    {
        $topology = $node['topology'] ?? 'sequential';
        $approvers = $node['approvers'] ?? [];
        $rework = $node['rework_policy'] ?? 'none';
        $sla = $node['sla_seconds'] ?? null;
        $forbid = $node['forbid_self_approval'] ?? true;
        $delegation = $node['allow_delegation'] ?? false;
        if (!in_array($topology, ['sequential', 'parallel_all', 'parallel_any', 'quorum'], true)
            || !in_array($rework, ['none', 'restart_all', 'resume_from_rejecting_step'], true)
            || !is_bool($forbid) || !is_bool($delegation)
            || ($sla !== null && (!is_int($sla) || $sla < 1 || $sla > 2_592_000))
            || !is_array($approvers) || !array_is_list($approvers) || count($approvers) < 1 || count($approvers) > 100) {
            throw self::invalid();
        }
        $total = 0;
        $seen = [];
        foreach ($approvers as &$approver) {
            if (!is_array($approver)) {
                throw self::invalid();
            }
            $type = $approver['type'] ?? null;
            $weight = $approver['weight'] ?? 1;
            $department = $approver['department_id'] ?? null;
            $policy = $approver['ambiguous_dept_policy'] ?? 'reject';
            $id = match ($type) {
                'user' => self::uuid($approver['user_id'] ?? null) ? $approver['user_id'] : throw self::invalid(),
                'role' => is_string($role = $approver['role'] ?? null) && $roleExists($role) ? $role : throw self::invalid(),
                'department_head' => $department ?? '',
                default => throw self::invalid(),
            };
            if (!is_int($weight) || $weight < 1 || $weight > 10_000 || ($department !== null && !self::uuid($department))
                || !in_array($policy, ['reject', 'first'], true) || isset($seen[$type.':'.$id.':'.$department])) {
                throw self::invalid();
            }
            $seen[$type.':'.$id.':'.$department] = true;
            $total += $weight;
            $approver['weight'] = $weight;
        }
        unset($approver);
        $quorum = match ($topology) {
            'parallel_any' => 1,
            'quorum' => $node['quorum_weight'] ?? null,
            default => $total,
        };
        if (!is_int($quorum) || $quorum < 1 || $quorum > $total) {
            throw self::invalid();
        }

        return new self($topology, $quorum, $total, $approvers, $forbid, $delegation, $rework, $sla);
    }

    public static function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $id) === 1;
    }

    private static function invalid(): DomainProblem
    {
        return WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_APPROVER');
    }
}
