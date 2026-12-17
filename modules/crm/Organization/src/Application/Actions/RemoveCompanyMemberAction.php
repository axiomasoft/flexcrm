<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Organization\Application\Dtos\MemberRemovalPreviewInput;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;

final readonly class RemoveCompanyMemberAction
{
    public function __construct(
        private OrgTransaction $transactions,
        private OrgMemberRepository $members,
        private MemberAuthority $authority,
        private RemoveMemberAction $deactivation,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
        private JcsCanonicalizer $canonical,
    ) {}

    public function preview(MemberRemovalPreviewInput $input, array $decision, bool $lock = false): array
    {
        $claims = $decision['claims'];
        $company = $claims['company_id'];
        $user = $input->userId;
        $member = $this->members->preview($company, $user, $lock);
        $this->authority->verifyRemoval($claims, $user, $decision['sessionEpoch'], $decision['sessionKey']);
        $access = $this->authority->preview($company, $user);
        $version = $access['version'];
        if ($input->expectedVersion > 0 && $input->expectedVersion !== $version) {
            throw OrganizationProblems::fromCode('membership_changed', 412);
        }
        $ref = hash('sha256', $this->canonical->canonicalize(json_encode(
            [$decision, $user, $member, $access], JSON_THROW_ON_ERROR,
        ), zeroFloat: true));
        $reasons = [];
        if ($access['last']) {
            $reasons[] = 'last_company_owner';
        }
        if ($member['heads'] !== []) {
            $reasons[] = 'reassign_department_head';
        }
        if ($user === $claims['actor_id']) {
            $reasons[] = 'self_removal';
        }

        return [
            'previewRef' => $ref, 'membershipETag' => '"v'.$version.'-'.substr($ref, 0, 8).'"',
            'companyId' => $company, 'currentVersion' => $version, 'canRemove' => $reasons === [], 'reasons' => $reasons,
            'impact' => ['departmentCount' => count($member['departments']), 'headCount' => count($member['heads']),
                'roleCount' => count($access['roles'])],
            'roles' => array_column($access['roles'], 'name'),
        ];
    }

    public function validate(array $command): void
    {
        $decision = $command['payload'];
        if ($command['actor_id'] !== $decision['claims']['actor_id'] || $command['subject_id'] !== $decision['user']) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $preview = $this->preview(new MemberRemovalPreviewInput($command['subject_id'], $decision['version']),
            array_intersect_key($decision, array_flip(['claims', 'sessionEpoch', 'sessionKey'])), true);
        if (!$preview['canRemove'] || !hash_equals($preview['previewRef'], $decision['previewRef'])) {
            throw OrganizationProblems::fromCode('membership_changed', 412);
        }
    }

    /** The dispatcher has fenced and settled this exact lease in the same transaction. */
    public function execute(array $command): void
    {
        $this->validate($command);
        $claims = $command['payload']['claims'];
        $user = $command['subject_id'];
        $operation = $command['operation_id'];
        $actor = new OrgActorContext($claims['account_id'], $claims['company_id'], $claims['company_mode'],
            $claims['actor_id'], $claims['active_role_id']);
        $result = $this->members->closeCompany($this->transactions->scope(), $user, $claims['access_epoch'], $operation);
        $epoch = $this->authority->revoke($actor->companyId, $user);
        $this->outbox->publish($actor, new OrgDomainEvent($this->uuids->nextUuidV7(), 'org.member.removed',
            new DateTimeImmutable(), 'org:member:'.$actor->companyId.':'.$user,
            ['company_id' => $actor->companyId, 'user_id' => $user, 'access_epoch' => $epoch]),
            $epoch, $epoch, $actor->companyId, ['events_audit']);
        if ($result['account_revoked']) {
            $this->deactivation->recordDeactivation($actor, $user, $claims, $operation, $result);
        }
    }
}
