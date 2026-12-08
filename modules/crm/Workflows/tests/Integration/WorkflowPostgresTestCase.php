<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowEvents;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Infrastructure\Providers\WorkflowsServiceProvider;
use FlexCrm\Modules\Tasks\Tests\Integration\TasksCorePostgresTestCase;
use Illuminate\Container\Container;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;

require_once dirname(__DIR__).'/Unit/bootstrap.php';
require_once dirname(__DIR__, 3).'/Tasks/tests/Integration/TasksCorePostgresTestCase.php';

abstract class WorkflowPostgresTestCase extends TasksCorePostgresTestCase
{
    /** @var list<string> */
    protected array $extraCompanies = [];

    protected function container(string $actor, ?PostgresConnection $connection = null, ?TariffGatePort $tariff = null): Container
    {
        $connection ??= $this->runtime;
        $access = $this->createStub(AccessPipeline::class);
        $access->method('prepare')->willReturnCallback(function (string $permission, array $fields, ?string $feature, ?array $input)
            use ($connection, $actor): PreparedAuthorization {
            self::assertSame(0, $connection->transactionLevel());

            return new PreparedAuthorization($connection, $this->account, $this->company, $actor, 'user', $actor, $this->roleId,
                'super_admin', $actor, $this->roleId, 1, 1, 1, 1, 1, 1, $permission, ResolvedFieldPolicy::fromRules([]),
                dataScope: 'company', companyScopeIds: [$this->company], mutation: $input !== null);
        });
        $access->method('execute')->willReturnCallback(fn (PreparedAuthorization $auth, callable $work) =>
            $this->tenantTx($connection, $work, actor: $actor));
        if ($tariff === null) {
            $tariff = $this->createStub(TariffGatePort::class);
            $tariff->method('requireFeature')->willReturnCallback(static function () use ($connection): EntitlementDecision {
                self::assertSame(0, $connection->transactionLevel());

                return new EntitlementDecision(1, false);
            });
        }
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        (new WorkflowsServiceProvider($app))->register();
        $app->instance(WorkflowEvents::class, $this->createStub(WorkflowEvents::class));
        $app->instance(AccessPipeline::class, $access);
        $app->instance(TariffGatePort::class, $tariff);

        return $app;
    }

    protected function definition(?string $company = null): string
    {
        $id = UuidV7::generate();
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $db->table('tasks.proc_definitions')->insert([
            'id' => $id, 'company_id' => $company ?? $this->company, 'kind' => 'dag_workflow', 'slug' => 'draft-'.$id,
        ]), company: $company);

        return $id;
    }

    protected function graph(array $node = ['type' => 'timer', 'delay_seconds' => 3_600]): array
    {
        return [
            'nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'middle'] + $node, ['id' => 'end', 'type' => 'end']],
            'edges' => [['from' => 'start', 'to' => 'middle'], ['from' => 'middle', 'to' => 'end']],
        ];
    }

    protected function assertWorkflowProblem(int $status, string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Expected '.$code);
        } catch (DomainProblem|WireError $error) {
            self::assertSame($status, ($error instanceof DomainProblem ? $error->httpStatus() : $error->status));
            self::assertSame($code, $error->errorCode);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime, $this->company)) {
            foreach ([$this->company, ...$this->extraCompanies] as $company) {
                $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($company): void {
                    $db->table('tasks.proc_instances')->where('company_id', $company)->delete();
                    $db->table('tasks.proc_drafts')->where('company_id', $company)->delete();
                    $db->table('tasks.proc_definitions')->where('company_id', $company)->update(['current_published_version_id' => null]);
                    $db->table('tasks.proc_versions')->where('company_id', $company)->delete();
                    $db->table('tasks.proc_definitions')->where('company_id', $company)->delete();
                    $db->table('tasks.proc_templates')->where('company_id', $company)->delete();
                }, company: $company);
            }
        }
        parent::tearDown();
    }
}
