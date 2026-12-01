<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgRecurrenceRepository;
use Illuminate\Database\PostgresConnection;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

abstract class TasksAdvancedPostgresTestCase extends TasksCorePostgresTestCase
{
    protected function seedProject(string $code = 'P46'): string
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $db->table('tasks.tsk_projects')
            ->insertGetId(['company_id' => $this->company, 'code' => $code, 'name' => $code]));
    }

    protected function tariff(string $key, ?string $limit): TariffGatePort
    {
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('limitFor')->willReturnCallback(
            fn (string $account, string $requested): ?string => $account === $this->account && $requested === $key
                ? $limit : throw new \LogicException('Unexpected quota lookup.'),
        );

        return $tariff;
    }

    protected function seedRule(array $fields = []): string
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): string =>
            (new PgRecurrenceRepository())->create($db, $this->company, $this->actor, $fields + [
                'title' => 'Before edit', 'rfc5545_rrule' => 'FREQ=DAILY', 'tz_name' => 'Europe/Berlin',
                'wall_time' => '02:30:00', 'anchor_local_date' => '2026-03-28', 'catchup_policy' => 'skip_missed',
            ]));
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime, $this->company)) {
            $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
                $db->table('tasks.tsk_tasks')->where('company_id', $this->company)->whereNotNull('recurrence_rule_id')->delete();
                $db->table('tasks.tsk_recurrence_rules')->where('company_id', $this->company)->delete();
                $db->table('tasks.tsk_templates')->where('company_id', $this->company)->delete();
            });
        }
        parent::tearDown();
    }
}
