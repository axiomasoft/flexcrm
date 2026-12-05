<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Stage\Actions\ReadSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class DealListVisibilityBatchTest extends TestCase
{
    public function testDealListReloadsThePageOnceAndSkipsHiddenRows(): void
    {
        $visible = self::deal('019bb366-5a00-7000-8000-000000000010', 'owner');
        $denied = self::deal('019bb366-5a00-7000-8000-000000000011', 'hidden');
        $revoked = self::deal('019bb366-5a00-7000-8000-000000000012', 'owner');
        $records = $this->createMock(SalesRecordRepository::class);
        $records->expects(self::once())->method('page')->with(SalesEntity::Deal, null)->willReturn([$visible, $denied, $revoked]);
        $records->expects(self::never())->method('findVisible');
        $records->expects(self::once())->method('findVisibleByIds')
            ->with(SalesEntity::Deal, [$visible['id'], $revoked['id']])
            ->willReturn([$visible['id'] => $visible]);

        $listed = $this->action($records)->page(SalesEntity::Deal, null);

        self::assertSame([$visible['id']], array_column($listed, 'id'));
        self::assertSame('10', $listed[0]['amount_minor']);
    }

    public function testDealListFailsClosedWhenAReloadedRowChangesFacts(): void
    {
        $deal = self::deal('019bb366-5a00-7000-8000-000000000013', 'owner');
        $changed = $deal;
        $changed['stage_id'] = '019bb366-5a00-7000-8000-000000000099';
        $records = $this->createMock(SalesRecordRepository::class);
        $records->method('page')->willReturn([$deal]);
        $records->expects(self::never())->method('findVisible');
        $records->expects(self::once())->method('findVisibleByIds')->willReturn([$deal['id'] => $changed]);

        try {
            $this->action($records)->page(SalesEntity::Deal, null);
            self::fail('A changed deal must not be served from the stale list row.');
        } catch (DomainProblem $error) {
            self::assertSame('authorization_changed', $error->legacyV1Code());
        }
    }

    private function action(SalesRecordRepository $records): ReadSalesRecordAction
    {
        $auth = new PreparedAuthorization(new \stdClass(), 'account', 'company', 'actor', 'user', 'actor', 'role', 'sales',
            'session', 'assignment', 1, 1, 1, 1, 1, 1, 'crm.deal.view', ResolvedFieldPolicy::resolve([], []));
        $access = $this->createMock(AccessPipeline::class);
        $access->method('prepare')->willReturnCallback(static function (string $permission, array $fields, ?string $feature = null, ?array $input = null, array $query = [], ?array $resource = null, array $narrowing = [], bool $collection = false) use ($auth): PreparedAuthorization {
            if (($resource['owner_id'] ?? null) === 'hidden') {
                throw SalesProblems::fromCode('authorization_denied', 403, 'Denied');
            }

            return $auth;
        });
        $access->method('execute')->willReturnCallback(static fn (PreparedAuthorization $authorization, \Closure $work): mixed => $work());
        $fields = $this->createStub(FieldPolicyEnforcer::class);
        $fields->method('projectRead')->willReturnCallback(static fn (ResolvedFieldPolicy $policy, array $row): array => $row);

        return new ReadSalesRecordAction($access, $fields, $this->createStub(ScopedDatabasePort::class), $records);
    }

    /** @return array<string, mixed> */
    private static function deal(string $id, string $owner): array
    {
        return [
            'id' => $id,
            'company_id' => '019bb366-5a00-7000-8000-000000000001',
            'owner_id' => $owner,
            'owner_department_id' => null,
            'pipeline_id' => '019bb366-5a00-7000-8000-000000000006',
            'stage_id' => '019bb366-5a00-7000-8000-000000000007',
            'stage_code' => 'open',
            'status' => 'open',
            'currency' => 'RUB',
            'version' => 1,
            'title' => 'Deal',
            'amount_mode' => 'manual',
            'amount_minor' => 10,
        ];
    }
}
