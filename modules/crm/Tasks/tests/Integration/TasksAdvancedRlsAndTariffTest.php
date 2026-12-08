<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTaskTemplateRepository;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksAdvancedPostgresTestCase.php';

#[Group('TasksAdvanced')]
final class TasksAdvancedRlsAndTariffTest extends TasksAdvancedPostgresTestCase
{
    public function testRuntimeRoleHasZeroOtherCompanyVisibilityAcrossAllAdvancedTables(): void
    {
        $project = $this->seedProject();
        $a = $this->seedTask($this->actor, ['project_id' => $project]);
        $b = $this->seedTask($this->actor, ['project_id' => $project]);
        $this->seedRule();
        [$scoped] = $this->services($this->actor);
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($a, $b, $project, $scoped): void {
            $db->table('tasks.tsk_dependencies')->insert([
                'company_id' => $this->company, 'project_id' => $project, 'predecessor_task_id' => $a,
                'successor_task_id' => $b, 'dependency_type' => 'FS',
            ]);
            self::assertNotEmpty((new PgTaskTemplateRepository($scoped))->create($this->company, $this->actor, 'Test',
                new TaskTemplateTree([['node_key' => 'root', 'title' => 'Root']])));
        });
        $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
            self::assertSame('crm_core_runtime', $db->scalar('SELECT current_user'));
            foreach (['tsk_dependencies', 'tsk_templates', 'tsk_template_children', 'tsk_recurrence_rules'] as $table) {
                self::assertSame(1, $db->table('tasks.'.$table)->where('company_id', $this->company)->count());
            }
        });
        $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
            foreach (['tsk_dependencies', 'tsk_templates', 'tsk_template_children', 'tsk_recurrence_rules'] as $table) {
                self::assertSame(0, $db->table('tasks.'.$table)->where('company_id', $this->company)->count());
            }
        }, company: UuidV7::generate());
    }
}
