<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Projects\Domain\ValueObjects\DeterministicSpaceIds;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
use PHPUnit\Framework\TestCase;

final class DeterministicSpaceIdsAndUrnTest extends TestCase
{
    public function test_generates_stable_uuidv5_and_canonical_urns(): void
    {
        $accountId = '0194f3a0-1001-7000-8000-000000000001';
        $projectId = '0194f3a0-2002-7000-8000-000000000002';

        $first = DeterministicSpaceIds::forProject($accountId, $projectId);
        $second = DeterministicSpaceIds::forProject(strtoupper($accountId), '  '.$projectId.'  ');

        self::assertSame($first->driveId, $second->driveId);
        self::assertSame($first->chatSpaceId, $second->chatSpaceId);
        self::assertSame($first->feedGroupId, $second->feedGroupId);

        // Distinct sibling workspace UUIDs
        self::assertNotSame($first->driveId, $first->chatSpaceId);
        self::assertNotSame($first->driveId, $first->feedGroupId);
        self::assertNotSame($first->chatSpaceId, $first->feedGroupId);

        // RFC 9562 UUIDv5 version nibble '5' and variant nibble '[89ab]'
        foreach ([$first->driveId, $first->chatSpaceId, $first->feedGroupId] as $spaceUuid) {
            self::assertMatchesRegularExpression(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
                $spaceUuid,
            );
        }

        // Exact cross-cell seed parity (`<account_id>:<project_id>`)
        $expectedChatId = DeterministicSpaceIds::uuidV5('018f1500-0000-7000-8000-00000000c4a7', $accountId.':'.$projectId);
        $expectedFeedId = DeterministicSpaceIds::uuidV5('018f1500-0000-7000-8000-00000000feed', $accountId.':'.$projectId);
        self::assertSame($expectedChatId, $first->chatSpaceId);
        self::assertSame($expectedFeedId, $first->feedGroupId);

        // Different account produces isolated space IDs
        $otherAccount = DeterministicSpaceIds::forProject('0194f3a0-9999-7000-8000-000000000099', $projectId);
        self::assertNotSame($first->driveId, $otherAccount->driveId);

        // 4 canonical immutable role Principal-Group URNs
        $urns = ProjectPrincipalUrn::allProjectRoleUrns($projectId);
        self::assertSame([
            'owner' => 'urn:flex:project:'.$projectId.':owner',
            'moderator' => 'urn:flex:project:'.$projectId.':moderator',
            'member' => 'urn:flex:project:'.$projectId.':member',
            'guest' => 'urn:flex:project:'.$projectId.':guest',
        ], $urns);

        // Database role names map cleanly to canonical URN suffixes
        self::assertSame(
            'urn:flex:project:'.$projectId.':owner',
            ProjectPrincipalUrn::forProjectRole($projectId, 'project_owner')->value,
        );
        self::assertSame(
            'urn:flex:project:'.$projectId.':guest',
            ProjectPrincipalUrn::forProjectRole($projectId, 'external_guest')->value,
        );

        // Department ltree Principal-Group URN + parse round-trip
        $deptUrn = ProjectPrincipalUrn::forDepartment('hq.engineering.platform');
        self::assertSame('urn:flex:org:dept:hq.engineering.platform', (string) $deptUrn);
        $parsedDept = ProjectPrincipalUrn::parse($deptUrn->value);
        self::assertSame(ProjectPrincipalUrn::KIND_DEPARTMENT, $parsedDept->kind);
        self::assertSame('hq.engineering.platform', $parsedDept->deptPath);

        $parsedRole = ProjectPrincipalUrn::parse($urns['moderator']);
        self::assertSame(ProjectPrincipalUrn::KIND_PROJECT_ROLE, $parsedRole->kind);
        self::assertSame($projectId, $parsedRole->projectId);
        self::assertSame('moderator', $parsedRole->urnRole);
    }

    public function test_rejects_malformed_urn_and_uuid_fail_closed(): void
    {
        try {
            $ignored = ProjectPrincipalUrn::parse('urn:flex:project:not-a-uuid:owner');
            unset($ignored);
            self::fail('Expected malformed project URN to throw DomainProblem.');
        } catch (DomainProblem $e) {
            self::assertSame('projects.invalid_principal_urn', $e->errorCode);
        }

        try {
            $ignored = DeterministicSpaceIds::forProject('bad-uuid', '0194f3a0-2002-7000-8000-000000000002');
            unset($ignored);
            self::fail('Expected malformed accountId to throw DomainProblem.');
        } catch (DomainProblem $e) {
            self::assertSame('projects.invalid_uuid', $e->errorCode);
        }
    }
}
