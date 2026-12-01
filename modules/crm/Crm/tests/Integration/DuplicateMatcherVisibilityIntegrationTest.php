<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Crm\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use FlexCrm\Modules\Crm\Infrastructure\Access\AzGuardDuplicateVisibility;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgDuplicateSearchRepository;
use Illuminate\Database\PostgresConnection;
use stdClass;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class DuplicateMatcherVisibilityIntegrationTest extends CrmPostgresTestCase
{
    public function testTwoLegDuplicateMatcherMasksForeignOwnedHitsInPostgres(): void
    {
        $repA = $this->actor;
        $repB = UuidV7::generate();
        $deptId = UuidV7::generate();

        $pdo = self::admin();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE crm_core_maintenance');
            $this->scope($pdo, null, 'system');
            $companyLabel = 'c_'.str_replace('-', '', $this->companyA);
            $deptLabel = 'd_'.str_replace('-', '', $deptId);
            self::sql($pdo, "INSERT INTO org.org_companies (id, label, kind, name, path)
                VALUES (?, ?, 'legal_entity', 'Company A', ?::ext.ltree) ON CONFLICT DO NOTHING",
                [$this->companyA, $companyLabel, $companyLabel]);
            self::sql($pdo, "INSERT INTO org.org_departments (id, company_id, label, name, path)
                VALUES (?, ?, ?, 'Enterprise Sales', ?::ext.ltree)", [$deptId, $this->companyA, $deptLabel, $deptLabel]);

            $pdo->exec('SET LOCAL ROLE crm_core_runtime');
            $this->scope($pdo, $this->companyA);
            $ownId = self::sql($pdo, "INSERT INTO crm.crm_companies
                (company_id, entity_kind, name, normalized_name, inn, primary_phone, owner_id, owner_department_id)
                VALUES (?, 'rf_org', 'Альфа Логистика', 'альфа логистика', '7707083893', '+74951112233', ?, ?) RETURNING id",
                [$this->companyA, $repA, $deptId])->fetchColumn();
            $otherId = self::sql($pdo, "INSERT INTO crm.crm_companies
                (company_id, entity_kind, name, normalized_name, inn, primary_phone, owner_id, owner_department_id)
                VALUES (?, 'rf_org', 'Альфа Холдинг', 'альфа холдинг', '7707083893', '+74959998877', ?, ?) RETURNING id",
                [$this->companyA, $repB, $deptId])->fetchColumn();
            self::sql($pdo, "INSERT INTO crm.crm_contact_channels
                (company_id, owner_type, owner_id, channel_type, raw_value, normalized_value, is_primary)
                VALUES (?, 'company', ?, 'phone', '+74959998877', '+74959998877', true)",
                [$this->companyA, $otherId]);

            $connection = new PostgresConnection($pdo);
            $scopedDb = $this->createStub(ScopedDatabasePort::class);
            $scopedDb->method('connection')->willReturn($connection);

            $auth = new PreparedAuthorization(
                new stdClass(), $this->account, $this->companyA, $repA, 'user', $repA,
                'role-id', 'sales_manager', 'session', 'assignment', 1, 1, 1, 1, 1, 1,
                'crm.company.view', ResolvedFieldPolicy::fromRules([]), dataScope: 'own', companyScopeIds: [$this->companyA],
            );
            $access = $this->createMock(AccessPipelinePort::class);
            $access->expects($this->once())->method('prepare')->willReturn($auth);
            $access->expects($this->once())->method('execute')->willReturnCallback(
                static fn (PreparedAuthorization $prepared, Closure $work): array => $work(),
            );

            $matcher = new DuplicateMatcher(
                $access,
                new PgDuplicateSearchRepository($scopedDb),
                new AzGuardDuplicateVisibility($scopedDb),
            );
            $matches = $matcher->match(RecordType::Company, [
                'inn' => '7707083893',
                'primary_phone' => '+7 (495) 999-88-77',
                'name' => 'Альфа Холдинг',
            ]);

            $byVisibility = [];
            foreach ($matches as $match) {
                $byVisibility[$match['visibility']][] = $match;
            }
            self::assertCount(1, $byVisibility['visible'] ?? []);
            self::assertCount(1, $byVisibility['restricted'] ?? []);
            self::assertSame($ownId, $byVisibility['visible'][0]['entity_id']);
            self::assertArrayNotHasKey('entity_id', $byVisibility['restricted'][0]);
            self::assertArrayNotHasKey('name', $byVisibility['restricted'][0]);
            self::assertArrayNotHasKey('inn', $byVisibility['restricted'][0]);
            self::assertSame('Enterprise Sales', $byVisibility['restricted'][0]['owner_department_name']);
        } finally {
            $pdo->rollBack();
        }
    }
}
