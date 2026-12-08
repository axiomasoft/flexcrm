<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Application\Draft\Actions\SaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Publish\Actions\PublishWorkflowAction;
use FlexCrm\Modules\Workflows\Contracts\WorkflowRuntime;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WorkflowPostgresTestCase.php';

#[Group('pg19')]
final class Safety22And23ImmutabilityAndDraftOnlyTest extends WorkflowPostgresTestCase
{
    public function testSecondPublicationLeavesRunningInstancePinnedAndTriggersRejectUpdates(): void
    {
        $definition = $this->definition();
        $editor = $this->container($this->actor);
        $publisher = $this->container(UuidV7::generate());
        $drafts = $editor->make(SaveWorkflowDraftAction::class);
        $publish = $publisher->make(PublishWorkflowAction::class);

        $drafts->studio($definition, 0, $this->graph());
        $first = $publish->execute($definition, 1);
        $runtime = $editor->make(WorkflowRuntime::class);
        $instance = $runtime->startInstance($definition, 'task', UuidV7::generate(), 'start-fixture');
        self::assertSame('waiting_event', $instance['status']);
        $drafts->studio($definition, 1, $this->graph(['type' => 'timer', 'delay_seconds' => 60]));
        $second = $publish->execute($definition, 2);
        self::assertSame(2, $second['version_no']);
        self::assertSame($first['id'], $runtime->describeInstance($instance['id'])['version_id']);
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime,
            fn (PostgresConnection $db) => $db->update('UPDATE tasks.proc_instances SET version_id = ? WHERE id = ?', [$second['id'], $instance['id']])));
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime,
            fn (PostgresConnection $db) => $db->update("UPDATE tasks.proc_versions SET graph_json = '{}' WHERE id = ?", [$first['id']])));
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime,
            fn (PostgresConnection $db) => $db->update("UPDATE tasks.proc_versions SET engine = 'temporal' WHERE id = ?", [$second['id']])));
    }

    public function testTemplateAndAiWriteDraftsOnlyAndLastEditorCannotPublish(): void
    {
        $definition = $this->definition();
        $template = UuidV7::generate();
        $graph = $this->graph();
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $db->table('tasks.proc_templates')->insert([
            'id' => $template, 'company_id' => $this->company, 'kind' => 'dag_workflow', 'slug' => 'template-'.$template,
            'source' => 'manual', 'blueprint_json' => json_encode(['graph' => $graph], JSON_THROW_ON_ERROR),
        ]));
        $editor = $this->container($this->actor);
        $drafts = $editor->make(SaveWorkflowDraftAction::class);
        self::assertSame('template_install', $drafts->install($template, $definition, 0)['origin']);
        self::assertSame('ai_prompt', $drafts->fromPrompt($definition, 1, $graph)['origin']);
        $this->assertWorkflowProblem(403, 'WFL_PUBLISH_SOD',
            fn () => $editor->make(PublishWorkflowAction::class)->execute($definition, 2));
        self::assertSame(0, $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->table('tasks.proc_versions')->where('company_id', $this->company)->count()));
    }
}
