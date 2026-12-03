<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Approval\Services;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Workflows\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\Workflows\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

final readonly class ApproverResolver
{
    public function __construct(private ApproverDirectory $directory, private AbsenceLookup $absence) {}

    /** @param Closure(Closure): mixed $read Local tenant reads use independent, short transactions. */
    public function prepare(Closure $read, string $company, string $initiator, ?string $department, ApprovalSpec $spec): array
    {
        return $this->resolve($read, $company, $initiator, $department, $spec, true);
    }

    public function local(ConnectionInterface $db, string $company, string $initiator, ?string $department, ApprovalSpec $spec,
        array $excluded = [], bool $allowLocalOnly = false): array
    {
        // Leased wakeups can resolve only from the company directory because they run in Tx1.
        if (!$allowLocalOnly && $this->absence->available()) {
            throw WorkflowsProblems::fromCode('APPROVER_PREPARATION_REQUIRED');
        }

        return $this->resolve(static fn (Closure $work): mixed => $work($db), $company, $initiator, $department, $spec, false, $excluded);
    }

    private function resolve(Closure $read, string $company, string $initiator, ?string $department, ApprovalSpec $spec,
        bool $checkAbsence, array $excluded = []): array
    {
        $slots = [];
        foreach ($spec->approvers as $approver) {
            $candidates = $read(fn (ConnectionInterface $db): array => $this->directory->candidates($db, $company, $initiator, $department, $approver));
            $slot = $this->select($read, $company, $initiator, $spec->forbidSelf, $candidates, $excluded, $checkAbsence);
            if ($slot === null) {
                throw WorkflowsProblems::fromCode('NO_ELIGIBLE_APPROVER');
            }
            $slots[] = $slot + ['weight' => $approver['weight'], 'spec' => $approver];
            $excluded[] = $slot['effective_user_id'];
        }

        return $slots;
    }

    private function select(Closure $read, string $company, string $initiator, bool $forbidSelf, array $candidates, array $excluded,
        bool $checkAbsence): ?array
    {
        $now = new DateTimeImmutable();
        foreach ($candidates as $original) {
            $visited = [];
            $current = $original;
            $absenceId = null;
            while ($current !== null && !in_array($current, $excluded, true) && (!$forbidSelf || $current !== $initiator)
                && $read(fn (ConnectionInterface $db): bool => $this->directory->isActive($db, $company, $current))) {
                if (isset($visited[$current]) || count($visited) > 3) {
                    throw WorkflowsProblems::fromCode('OOO_CHAIN_CYCLE');
                }
                $visited[$current] = true;
                $absence = $checkAbsence ? $this->absence->active($company, $current, $now) : null;
                if ($absence === null) {
                    return [
                        'original_user_id' => $original, 'effective_user_id' => $current,
                        'acting_mode' => $absenceId === null ? 'direct' : 'ooo_deputy', 'absence_ref_id' => $absenceId,
                    ];
                }
                $absenceId ??= $absence['id'];
                $current = $absence['deputy_id'];
            }
        }

        return null;
    }
}
