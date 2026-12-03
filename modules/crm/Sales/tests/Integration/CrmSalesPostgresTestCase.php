<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Domain\Stage\StageTransitionRules;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgSalesRecordRepository;
use FlexCrm\Modules\Sales\Infrastructure\StateMachine\GuardedSalesStateMachine;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/CrmPostgresTestCase.php';

abstract class CrmSalesPostgresTestCase extends CrmPostgresTestCase
{
    /** @return array{PostgresConnection, ScopedDatabasePort, PgSalesRecordRepository, StageTransitioner} */
    protected function sales(PDO $pdo): array
    {
        $db = new PostgresConnection($pdo);
        $scope = new ScopeContext('flexcrm', $this->account, 'test', $this->companyA, ScopeMode::Scoped,
            [$this->companyA], $this->actor, $this->actor, SchemaSearchPath::from(['crm', 'pg_temp']), scopeGucNoun: 'company');
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('connection')->willReturn($db);
        $database->method('scope')->willReturn($scope);
        $database->method('isActive')->willReturnCallback(static fn (): bool => $db->transactionLevel() > 0);
        $database->method('run')->willReturnCallback(function (callable $work) use ($db, $pdo): mixed {
            if ($db->transactionLevel() > 0) {
                return $work();
            }

            return $db->transaction(function () use ($pdo, $work): mixed {
                $this->scope($pdo, $this->companyA);

                return $work();
            });
        });
        $records = new PgSalesRecordRepository($database);
        $stages = new StageTransitioner($records, new GuardedSalesStateMachine($database, new StateMachineSqlGuard()),
            new StageTransitionRules(), $this->createStub(SalesEventPublisher::class));

        return [$db, $database, $records, $stages];
    }

    /** @return array{string, string, string} */
    protected function pipeline(PDO $pdo, SalesEntity $entity): array
    {
        $id = self::sql($pdo, "INSERT INTO crm.crm_pipelines (company_id, entity_type, code, name, is_default, allow_reopen)
            VALUES (?, ?, 'sales', 'Sales', true, true) RETURNING id", [$this->companyA, $entity->value])->fetchColumn();
        $stages = [];
        foreach (['open', 'open', 'won'] as $order => $semantics) {
            $stages[] = self::sql($pdo, 'INSERT INTO crm.crm_stages
                (company_id, pipeline_id, code, name, semantics, win_probability, default_forecast_category, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id', [
                $this->companyA, $id, 'stage_'.$order, 'Stage '.$order, $semantics,
                $semantics === 'won' ? 100 : 20 + $order, $semantics === 'won' ? 'closed_won' : 'pipeline', $order,
            ])->fetchColumn();
        }

        return [$id, $stages[1], $stages[2]];
    }
}
