<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\Dtos\TransferDepartmentMemberInput;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgDepartmentRepository;

final readonly class TransferDepartmentMemberAction
{
    public function __construct(
        private DepartmentChangePreviewAction $preview,
        private DepartmentTreeService $tree,
        private PgDepartmentRepository $departments,
        private OrgDirectoryWriter $writer,
    ) {}

    /** Invoked by OrgCommand inside the transaction that records the command receipt. */
    public function execute(
        OrgActorContext $actor, AccessProof $proof, TransferDepartmentMemberInput $input, string $operation,
        PreparedDepartmentAdmission $source, PreparedDepartmentAdmission $target,
    ): array {
        $plan = $this->preview->confirm($actor, $proof, $input->previewInput(), $input->previewRef, $input->expectedOrgEpoch,
            $source, $target);
        $this->moveMember($actor, $plan['sourceMembers'][0], $input->targetDepartmentId, $input->memberRole, $input->isPrimary);
        if ($plan['vacateHead']) {
            $this->writer->updateDepartment($input->departmentId, $actor->companyId, ['head_user_id' => null]);
        }
        $epoch = $this->departments->advanceMembershipEpoch($actor->companyId, [$input->departmentId, $input->targetDepartmentId]);

        return ['departmentId' => $input->targetDepartmentId, 'orgEpoch' => $epoch, 'operationId' => $operation];
    }

    /** The established remove/add event pair allows existing projections to consume a transfer. */
    public function moveMember(OrgActorContext $actor, array $source, string $target, string $role, bool $primary): void
    {
        $this->tree->removeMember($actor, $actor->companyId, $source['department_id'], $source['user_id']);
        try {
            $this->tree->assignMember($actor, $actor->companyId, $target, $source['user_id'], $role, $primary);
        } catch (\Illuminate\Database\QueryException $error) {
            if ((string) $error->getCode() === '23505') {
                throw OrganizationProblems::fromCode('primary_department_conflict', 409, previous: $error);
            }
            throw $error;
        }
    }
}
