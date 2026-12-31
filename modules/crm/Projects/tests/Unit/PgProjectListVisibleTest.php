<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Unit;

use FlexCrm\Modules\Projects\Application\Queries\ListProjectsInput;
use FlexCrm\Modules\Projects\Application\Queries\ListProjectsQuery;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectRepository;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class PgProjectListVisibleTest extends TestCase
{
    private const string COMPANY_A = '0194f3a0-1002-7000-8000-000000000002';

    private const string COMPANY_B = '0194f3a0-1008-7000-8000-000000000008';

    private const string OTHER_COMPANY = '0194f3a0-1009-7000-8000-000000000009';

    private const string PROJECT_ID = '0194f3a0-1005-7000-8000-000000000005';

    private const string AFTER_ID = '0194f3a0-1004-7000-8000-000000000004';

    public function test_list_visible_seeks_each_company_before_limit(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::once())
            ->method('select')
            ->with(
                self::callback(static function (string $sql): bool {
                    return str_contains($sql, 'unnest(?::uuid[]) AS scope(company_id)')
                        && str_contains($sql, 'company_id = scope.company_id')
                        && str_contains($sql, 'ORDER BY id ASC')
                        && str_contains($sql, 'LIMIT ?')
                        && ! str_contains($sql, 'company_id = ANY');
                }),
                self::callback(static function (array $bindings): bool {
                    return $bindings === [
                        '{'.self::COMPANY_A.','.self::COMPANY_B.'}',
                        'active',
                        'active',
                        null,
                        null,
                        self::AFTER_ID,
                        self::AFTER_ID,
                        20,
                        20,
                    ];
                }),
            )
            ->willReturn([$this->projectRow(self::COMPANY_A)]);

        $projects = (new PgProjectRepository($connection))->listVisible(
            status: 'active',
            limit: 20,
            afterId: self::AFTER_ID,
            companyIds: [strtoupper(self::COMPANY_A), self::COMPANY_B, self::COMPANY_A, 'not-a-uuid'],
        );

        self::assertCount(1, $projects);
        self::assertSame(self::PROJECT_ID, $projects[0]->id);
        self::assertSame(self::COMPANY_A, $projects[0]->companyId);
    }

    public function test_list_visible_does_not_query_without_a_company(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::never())->method('select');

        $projects = (new PgProjectRepository($connection))->listVisible(companyIds: ['not-a-uuid']);

        self::assertSame([], $projects);
    }

    public function test_list_query_passes_visible_companies_into_the_page(): void
    {
        $visible = $this->project(self::COMPANY_A, self::PROJECT_ID);
        $hidden = $this->project(self::OTHER_COMPANY, '0194f3a0-1006-7000-8000-000000000006');
        $repo = new class($visible, $hidden) implements ProjectRepository {
            /** @var list<string>|null */
            public ?array $companyIds = null;

            public function __construct(
                private Project $visible,
                private Project $hidden,
            ) {}

            public function createWithOutbox(Project $project, ProjectMember $ownerMember, string $accountId, string $operationId, string $idempotencyKey, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $project;
            }

            public function findById(string $projectId): ?Project
            {
                return null;
            }

            public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array
            {
                $this->companyIds = $companyIds;

                return [$this->hidden, $this->visible];
            }

            public function updateWithOutbox(Project $updated, int $expectedVersion, string $accountId, string $operationId, string $idempotencyKey, string $eventType, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $updated;
            }

            public function bumpAclEpochWithOutbox(string $projectId, string $accountId, string $operationId, string $idempotencyKey, string $eventType, callable $payloadBuilder, ?string $traceparent = null, ?callable $inTxMutation = null): Project
            {
                throw new \RuntimeException('Unused');
            }

            public function markProvisioningState(string $projectId, string $provisioningState): void {}
        };

        $output = (new ListProjectsQuery($repo))->execute(new ListProjectsInput(), $this->context());

        self::assertSame([self::COMPANY_A], $repo->companyIds);
        self::assertCount(1, $output->items);
        self::assertSame(self::PROJECT_ID, $output->items[0]['project_id']);
        self::assertNull($output->nextAfterId);
    }

    private function context(): OperationContext
    {
        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString('0194f3a0-1001-7000-8000-000000000001'),
            activeScopeId: UuidV7::fromString(self::COMPANY_A),
            scopeMode: 'single',
            visibleScopeIds: [self::COMPANY_A],
            actorId: UuidV7::fromString('0194f3a0-1003-7000-8000-000000000003'),
            activeRoleId: null,
            scopePath: 'hq',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-1007-7000-8000-000000000007'),
            idempotencyKey: 'idem-list',
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    private function project(string $companyId, string $projectId): Project
    {
        return new Project(
            id: $projectId,
            companyId: $companyId,
            code: 'PRJ-LIST',
            title: 'Listed',
            kind: 'project',
            visibility: 'private',
            status: 'active',
            driveId: '0194f3a0-1011-7000-8000-000000000011',
            chatSpaceId: '0194f3a0-1012-7000-8000-000000000012',
            feedGroupId: '0194f3a0-1013-7000-8000-000000000013',
            provisioningState: 'ready',
            aclEpoch: 1,
            version: 1,
            ownerUserId: '0194f3a0-1003-7000-8000-000000000003',
        );
    }

    /** @return \stdClass */
    private function projectRow(string $companyId): \stdClass
    {
        return (object) [
            'id' => self::PROJECT_ID,
            'company_id' => $companyId,
            'code' => 'PRJ-LIST',
            'title' => 'Listed',
            'kind' => 'project',
            'visibility' => 'private',
            'status' => 'active',
            'drive_id' => '0194f3a0-1011-7000-8000-000000000011',
            'chat_space_id' => '0194f3a0-1012-7000-8000-000000000012',
            'feed_group_id' => '0194f3a0-1013-7000-8000-000000000013',
            'provisioning_state' => 'ready',
            'acl_epoch' => 1,
            'version' => 1,
            'owner_user_id' => '0194f3a0-1003-7000-8000-000000000003',
            'features' => '{}',
            'scrum_config' => '{}',
            'custom_fields' => '{}',
            'created_at' => '',
            'updated_at' => '',
        ];
    }
}
