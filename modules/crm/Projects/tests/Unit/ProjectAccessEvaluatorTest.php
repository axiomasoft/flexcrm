<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Unit;

use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\Services\ProjectAccessEvaluator;
use FlexCrm\Modules\Projects\Domain\ValueObjects\DeterministicSpaceIds;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class ProjectAccessEvaluatorTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1001-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-1002-7000-8000-000000000002';

    private const string OWNER_ID = '0194f3a0-1003-7000-8000-000000000003';

    private const string GUEST_ID = '0194f3a0-1004-7000-8000-000000000004';

    private const string PROJECT_ID = '0194f3a0-1005-7000-8000-000000000005';

    public function test_external_guest_cannot_see_unexposed_entity_links(): void
    {
        $evaluator = new ProjectAccessEvaluator();
        $project = $this->makeProject('extranet', 'private');

        $guestMember = new ProjectMember(
            id: '0194f3a0-1006-7000-8000-000000000006',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            userId: self::GUEST_ID,
            projectRole: 'external_guest',
            guestScope: 'assigned_or_followed_only',
        );

        $unexposedAssignedLink = new ProjectEntityLink(
            id: '0194f3a0-1010-7000-8000-000000000010',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            entityType: 'sp.contract',
            entityId: '0194f3a0-2001-7000-8000-000000000001',
            exposeSummaryToGuests: false,
        );
        $exposedUnassignedLink = new ProjectEntityLink(
            id: '0194f3a0-1011-7000-8000-000000000011',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            entityType: 'sp.deliverable',
            entityId: '0194f3a0-2002-7000-8000-000000000002',
            exposeSummaryToGuests: true,
        );
        $exposedAssignedLink = new ProjectEntityLink(
            id: '0194f3a0-1012-7000-8000-000000000012',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            entityType: 'sp.milestone',
            entityId: '0194f3a0-2003-7000-8000-000000000003',
            exposeSummaryToGuests: true,
        );

        $ctx = $this->makeContext(self::GUEST_ID, 'extranet.client', ['plan:base']);
        $access = $evaluator->evaluateProjectAccess($project, $ctx, $guestMember);
        self::assertTrue($access['allowed']);
        self::assertSame('external_guest', $access['effectiveRole']);

        // Negative: expose_summary_to_guests = false MUST block even when assigned/followed!
        self::assertFalse($evaluator->canViewEntityLink($unexposedAssignedLink, $guestMember, 'external_guest', true));
        // Negative: assigned_or_followed_only MUST block unassigned links even if expose_summary_to_guests = true!
        self::assertFalse($evaluator->canViewEntityLink($exposedUnassignedLink, $guestMember, 'external_guest', false));
        // Positive: exposed AND assigned is visible
        self::assertTrue($evaluator->canViewEntityLink($exposedAssignedLink, $guestMember, 'external_guest', true));

        $filtered = $evaluator->filterVisibleEntityLinks(
            project: $project,
            links: [$unexposedAssignedLink, $exposedUnassignedLink, $exposedAssignedLink],
            member: $guestMember,
            effectiveRole: 'external_guest',
            assignedOrFollowedEntityKeys: [
                $unexposedAssignedLink->entityKey(),
                $exposedAssignedLink->entityKey(),
            ],
        );

        self::assertCount(1, $filtered);
        self::assertSame($exposedAssignedLink->entityId, $filtered[0]->entityId);
    }

    public function test_7contour_department_ltree_and_app_seat_intersection(): void
    {
        $evaluator = new ProjectAccessEvaluator();
        $project = $this->makeProject('project', 'private');
        $deptUser = '0194f3a0-1099-7000-8000-000000000099';

        $subDeptBinding = new ProjectDepartmentBinding(
            id: '0194f3a0-1020-7000-8000-000000000020',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            deptPath: 'hq.delivery',
            includeSubdepartments: true,
            defaultProjectRole: 'project_moderator',
        );

        $ctxSubDept = $this->makeContext($deptUser, 'hq.delivery.backend', ['plan:base']);
        $granted = $evaluator->evaluateProjectAccess($project, $ctxSubDept, null, [$subDeptBinding]);
        self::assertTrue($granted['allowed']);
        self::assertSame('project_moderator', $granted['effectiveRole']);
        self::assertContains('urn:flex:org:dept:hq.delivery', $granted['principalUrns']);

        // Missing required_app_seat denies access fail-closed
        $seatedMember = new ProjectMember(
            id: '0194f3a0-1021-7000-8000-000000000021',
            projectId: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            userId: $deptUser,
            projectRole: 'project_member',
            guestScope: 'project_wide',
            requiredAppSeat: 'app:construction',
        );
        $deniedSeat = $evaluator->evaluateProjectAccess($project, $ctxSubDept, $seatedMember, []);
        self::assertFalse($deniedSeat['allowed']);
        self::assertSame('app_seat_missing', $deniedSeat['reason']);
    }

    public function testMembershipAndDepartmentFactsAreBoundToThisActorProjectAndCompany(): void
    {
        $evaluator = new ProjectAccessEvaluator();
        $project = $this->makeProject('project', 'internal_company');
        $ctx = $this->makeContext(self::GUEST_ID, 'hq.team', ['plan:base']);
        foreach ([[self::OWNER_ID, self::COMPANY_ID], [self::PROJECT_ID, self::ACCOUNT_ID]] as [$id, $company]) {
            $member = new ProjectMember('member', $id, $company, self::GUEST_ID, 'project_owner');
            $dept = new ProjectDepartmentBinding('dept', $id, $company, 'hq', true, 'project_owner');
            foreach ([[$member, []], [null, [$dept]]] as [$direct, $bindings]) {
                $decision = $evaluator->evaluateProjectAccess($project, $ctx, $direct, $bindings);
                self::assertFalse($decision['allowed']);
                self::assertSame([], $decision['principalUrns']);
            }
        }
        $other = new ProjectMember('other', self::PROJECT_ID, self::COMPANY_ID, self::OWNER_ID, 'project_owner');
        self::assertFalse($evaluator->evaluateProjectAccess($project, $ctx, $other)['allowed']);
    }

    public function testGuestAssignmentsRequireTypedKeysAndLinksBelongingToThisProject(): void
    {
        $evaluator = new ProjectAccessEvaluator();
        $project = $this->makeProject('extranet', 'private');
        $link = new ProjectEntityLink('link', self::PROJECT_ID, self::COMPANY_ID, 'sp.contract', self::OWNER_ID, true);
        $foreign = new ProjectEntityLink('other', self::GUEST_ID, self::COMPANY_ID, 'sp.contract', self::OWNER_ID, true);
        self::assertFalse($evaluator->canViewEntityLink($link, null, 'unknown', true));
        self::assertSame([], $evaluator->filterVisibleEntityLinks([$link], null, 'external_guest', $project, [$link->entityId]));
        self::assertSame([$link], $evaluator->filterVisibleEntityLinks([$link, $foreign], null, 'external_guest', $project, [$link->entityKey()]));
        self::assertSame([], $evaluator->filterVisibleEntityLinks([$foreign], null, 'project_owner', $project));
    }

    private function makeProject(string $kind, string $visibility): Project
    {
        $spaces = DeterministicSpaceIds::forProject(self::ACCOUNT_ID, self::PROJECT_ID);

        return new Project(
            id: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            code: 'PRJ-EXT',
            title: 'Extranet Workspace',
            kind: $kind,
            visibility: $visibility,
            status: 'active',
            driveId: $spaces->driveId,
            chatSpaceId: $spaces->chatSpaceId,
            feedGroupId: $spaces->feedGroupId,
            provisioningState: 'ready',
            aclEpoch: 1,
            version: 1,
            ownerUserId: self::OWNER_ID,
        );
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(string $actorId, string $orgLtree, array $slots): OperationContext
    {
        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeScopeId: UuidV7::fromString(self::COMPANY_ID),
            scopeMode: 'single',
            visibleScopeIds: [self::COMPANY_ID],
            actorId: UuidV7::fromString($actorId),
            activeRoleId: null,
            scopePath: $orgLtree,
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-3000-7000-8000-000000000001'),
            idempotencyKey: 'idem-test',
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}
