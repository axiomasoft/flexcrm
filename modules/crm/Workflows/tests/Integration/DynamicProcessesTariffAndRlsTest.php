<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Contracts\WorkflowSignal;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WorkflowPostgresTestCase.php';

#[Group('pg19')]
final class DynamicProcessesTariffAndRlsTest extends WorkflowPostgresTestCase
{
    public function testSoloSuperAdminCannotStartOrApprove(): void
    {
        $app = $this->container($this->actor, tariff: $this->soloTariffs());
        $this->assertWireProblem(403, 'tariff_feature_disabled', fn () => $app->make(WorkflowRuntime::class)
            ->startInstance(UuidV7::generate(), 'task', UuidV7::generate(), 'start'));
        $this->assertWireProblem(403, 'tariff_feature_disabled', fn () => $app->make(WorkflowSignal::class)
            ->signalApprovalDecision(UuidV7::generate(), UuidV7::generate(), true, 'approve'));
    }

    public function testRuntimeCannotReadAnotherCompanyOrReadWithoutScope(): void
    {
        $company = UuidV7::generate();
        $this->extraCompanies[] = $company;
        $visible = $this->definition();
        $hidden = $this->definition($company);
        $rows = $this->tenantTx($this->runtime, fn (PostgresConnection $db): array =>
            $db->table('tasks.proc_definitions')->whereIn('id', [$visible, $hidden])->pluck('id')->all());
        self::assertSame([$visible], $rows);
        self::assertSame(0, $this->runtime->table('tasks.proc_definitions')->whereIn('id', [$visible, $hidden])->count());
    }
}
