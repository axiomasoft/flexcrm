<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository as BlueprintRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class ScopedTaskTemplateTest extends CanonicalTaskHttpTestCase
{
    public function test_template_round_trip_and_company_isolation_through_the_container(): void
    {
        $template = $this->template('Review');
        $this->inCompany($this->activeCompany, function (ScopedDatabasePort $db) use ($template): void {
            $role = $db->connection()->selectOne("SELECT session_user, current_user, current_setting('flexcrm.account_id') account, current_setting('flexcrm.company_id') company");
            self::assertSame(['crm_core_runtime', 'crm_core_runtime', $this->accountId, $this->activeCompany], array_values((array) $role));

            $repo = $this->app->make(TaskTemplateRepository::class);
            self::assertSame($template, $repo->save($template));
            $saved = $repo->findById($this->activeCompany, $template->id);
            self::assertNotNull($saved);
            self::assertSame($template->roleBindings, $saved->roleBindings);
            self::assertEquals($template->dagEdges, $saved->dagEdges);
            self::assertSame($template->recurrenceRrule, $saved->recurrenceRrule);
            [$root, $child] = $saved->nodesParentFirst();
            self::assertSame(['root', 30, 90], [$root['node_key'], $root['relative_start_offset_min'], $root['relative_due_offset_min']]);
            self::assertSame(['child', 'root', 'reviewer', true], [$child['node_key'], $child['parent_node_key'], $child['role_slot'], $child['requires_acceptance']]);

            $blueprints = $this->app->make(BlueprintRepository::class);
            $crossRead = $blueprints->tree($this->activeCompany, $template->id);
            self::assertTrue($crossRead->usesWorkdayOffsets);
            self::assertSame([30, 90], [$crossRead->nodes[0]->startOffset, $crossRead->nodes[0]->dueOffset]);
            self::assertSame([
                ['predecessor_node_key' => 'root', 'dependency_type' => 'SS', 'lag_minutes' => -17],
            ], $crossRead->nodes[1]->dependencies);

            $tree = new TaskTemplateTree([
                ['node_key' => 'start', 'title' => 'Start'],
                ['node_key' => 'finish', 'parent_node_key' => 'start', 'title' => 'Finish',
                    'relative_start_offset_min' => -25, 'relative_due_offset_min' => 80, 'calendar_mode' => 'calendar',
                    'intra_dependencies_json' => [['predecessor_node_key' => 'start', 'dependency_type' => 'FF', 'lag_minutes' => 9]]],
            ]);
            $id = $blueprints->create($this->activeCompany, self::ACTOR, 'Blueprint', $tree);
            self::assertSame('Blueprint', $blueprints->find($this->activeCompany, $id)['title']);
            self::assertEquals($tree, $blueprints->tree($this->activeCompany, $id));
            $legacy = $repo->findById($this->activeCompany, $id);
            self::assertNotNull($legacy);
            self::assertTrue($legacy->usesMinuteOffsets);
            $finish = $legacy->nodesParentFirst()[1];
            self::assertSame([-25, 80, 'calendar'], [$finish['relative_start_offset_min'], $finish['relative_due_offset_min'], $finish['calendar_mode']]);
            self::assertSame([['from' => 'start', 'to' => 'finish', 'dependency_type' => 'FF', 'lag_work_minutes' => 9]], $legacy->dagEdges);

            try {
                $_ = $repo->save($legacy);
                self::fail('Saving a minute-offset projection must fail before attempting to insert it.');
            } catch (DomainProblem $error) {
                self::assertSame('tasks.template_incompatible_format', $error->errorCode);
            }
            self::assertEquals($legacy, $repo->findById($this->activeCompany, $id));

            try {
                $_ = $blueprints->create($this->activeCompany, self::ACTOR, 'Lossy copy', $crossRead);
                self::fail('Copying a workday-offset projection through the legacy port must fail.');
            } catch (TaskRuleViolation $error) {
                self::assertSame('tsk_template_incompatible_format', $error->errorCode);
            }
            self::assertFalse($db->connection()->table('tasks.templates')->where('title', 'Lossy copy')->exists());

            try {
                $blueprints->replace($this->activeCompany, $id, 'Lossy replacement', $crossRead);
                self::fail('Replacing with a workday-offset projection must fail.');
            } catch (TaskRuleViolation $error) {
                self::assertSame('tsk_template_incompatible_format', $error->errorCode);
            }
            self::assertEquals($legacy, $repo->findById($this->activeCompany, $id));

            $blueprints->replace($this->activeCompany, $id, 'Renamed Blueprint', $tree);
            self::assertSame('Renamed Blueprint', $blueprints->find($this->activeCompany, $id)['title']);
            self::assertEquals($tree, $blueprints->tree($this->activeCompany, $id));

            try {
                $blueprints->replace($this->activeCompany, $template->id, 'Must stay unchanged', $tree);
                self::fail('Replacing through the legacy port must preserve canonical metadata.');
            } catch (TaskRuleViolation $error) {
                self::assertSame('tsk_template_incompatible_format', $error->errorCode);
            }
            self::assertEquals($saved, $repo->findById($this->activeCompany, $template->id));
        });

        $other = UuidV7::generate();
        $label = OrgIdentifier::companyLabel($other);
        $this->admin->transaction(function () use ($other, $label): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('org.org_companies')->insert([
                'id' => $other, 'label' => $label, 'kind' => 'legal_entity', 'name' => 'Second company',
                'parent_company_id' => $this->activeCompany, 'path' => OrgIdentifier::companyLabel($this->activeCompany).'.'.$label,
            ]);
            $this->admin->table('org.org_company_members')->insert(['company_id' => $other, 'user_id' => self::ACTOR]);
        });

        $this->inCompany($other, function (ScopedDatabasePort $db) use ($template): void {
            $repo = $this->app->make(TaskTemplateRepository::class);
            self::assertNull($repo->findById($template->companyId, $template->id));
            self::assertFalse($db->connection()->table('tasks.template_children')->where('template_id', $template->id)->exists());
        });
    }

    public function test_invalid_second_child_rolls_back_header_and_first_child(): void
    {
        $template = $this->template('');
        $this->inCompany($this->activeCompany, function (ScopedDatabasePort $db) use ($template): void {
            $repo = $this->app->make(TaskTemplateRepository::class);
            try {
                $_ = $repo->save($template);
                self::fail('PostgreSQL must reject the empty child title.');
            } catch (QueryException $error) {
                self::assertSame('23514', $error->errorInfo[0]);
            }
            self::assertNull($repo->findById($template->companyId, $template->id));
            self::assertFalse($db->connection()->table('tasks.template_children')->where('template_id', $template->id)->exists());
        });
    }

    private function inCompany(string $company, Closure $work): void
    {
        $this->tenant(function () use ($work): void {
            $db = $this->app->make(ScopedDatabasePort::class);
            $db->run(fn () => $work($db));
        }, company: $company);
    }

    private function template(string $childTitle): TaskTemplate
    {
        return new TaskTemplate(
            id: UuidV7::generate(), companyId: $this->activeCompany, title: 'Release', authorUserId: self::ACTOR,
            nodes: [
                ['node_key' => 'child', 'parent_node_key' => 'root', 'title' => $childTitle, 'role_slot' => 'reviewer', 'requires_acceptance' => true],
                ['node_key' => 'root', 'title' => 'Build', 'relative_start_offset_min' => 30, 'relative_due_offset_min' => 90],
            ],
            roleBindings: ['reviewer' => self::ACTOR], dagEdges: [['from' => 'root', 'to' => 'child', 'dependency_type' => 'SS', 'lag_work_minutes' => -17]],
            recurrenceRrule: 'FREQ=WEEKLY',
        );
    }
}
