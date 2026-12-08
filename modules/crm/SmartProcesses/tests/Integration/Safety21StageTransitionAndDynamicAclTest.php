<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Integration;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\VerticalSmartProcessRegistry;
use FlexCrm\Modules\SmartProcesses\Contracts\VerticalSmartProcessRegistry as VerticalSmartProcessRegistryApi;
use Illuminate\Database\PostgresConnection;

require_once __DIR__.'/SmartProcessPostgresTestCase.php';

final class Safety21StageTransitionAndDynamicAclTest extends SmartProcessPostgresTestCase
{
    public function testRouterEnforcesActiveRoleAndMandatoryFieldsBeforeFiringStage(): void
    {
        $entity = $this->createEntity('tickets', [['key' => 'resolution', 'type' => 'text']], [
            'stages' => [
                ['slug' => 'new', 'name' => 'New', 'kind' => 'initial', 'allowed_next' => ['won']],
                ['slug' => 'won', 'name' => 'Won', 'kind' => 'won', 'required_field_keys' => ['resolution']],
            ],
        ]);
        self::assertContains('sp.tickets.move_stage', $entity['permission_keys']);
        self::assertInstanceOf(VerticalSmartProcessRegistry::class, $this->app->make(VerticalSmartProcessRegistryApi::class));
        $target = $entity['stages'][1]['id'];
        $record = $this->data($this->dispatch('POST', '/tickets/records', ['title' => 'Mine']), 201);

        $other = UuidV7::generate();
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($entity, $other, $record): void {
            $db->table('tasks.proc_records')->insert([
                'company_id' => $this->company, 'entity_def_id' => $entity['id'], 'owner_id' => $other,
                'stage_id' => $record['stage_id'], 'title' => 'Other owner',
            ]);
        });
        self::assertCount(2, $this->data($this->dispatch('GET', '/tickets/records'), 200));
        $path = '/tickets/records/'.$record['id'];
        $this->activeRole = 'observer';
        self::assertCount(1, $this->data($this->dispatch('GET', '/tickets/records'), 200));
        self::assertSame(403, $this->dispatch('POST', $path.'/stage', ['stage_id' => $target, 'version' => 1])->getStatusCode());

        $this->activeRole = 'super_admin';
        self::assertSame(422, $this->dispatch('POST', $path.'/stage', ['stage_id' => $target, 'version' => 1])->getStatusCode());
        $this->data($this->dispatch('PATCH', $path, ['version' => 1, 'data' => ['resolution' => 'Resolved']]), 200);

        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($record): void {
            $db->table('tasks.proc_records')->where('id', $record['id'])->update(['is_locked' => true]);
        });
        self::assertSame(409, $this->dispatch('POST', $path.'/stage', ['stage_id' => $target, 'version' => 2])->getStatusCode());
        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($record): void {
            $db->table('tasks.proc_records')->where('id', $record['id'])->update(['is_locked' => false]);
        });
        $moved = $this->data($this->dispatch('POST', $path.'/stage', ['stage_id' => $target, 'version' => 2]), 200);
        self::assertSame($target, $moved['stage_id']);
        self::assertSame(3, $moved['version']);
    }

    public function testConnectionGuardAndDatabaseTriggerRejectDirectStageWrites(): void
    {
        $entity = $this->createEntity('tickets', [['key' => 'resolution', 'type' => 'text']], [
            'stages' => [
                ['slug' => 'new', 'name' => 'New', 'kind' => 'initial', 'allowed_next' => ['won']],
                ['slug' => 'won', 'name' => 'Won', 'kind' => 'won', 'required_field_keys' => ['resolution']],
                ['slug' => 'lost', 'name' => 'Lost', 'kind' => 'lost'],
            ],
        ]);
        $record = $this->data($this->dispatch('POST', '/tickets/records', ['title' => 'New']), 201);
        $target = $entity['stages'][1]['id'];
        $update = static fn (PostgresConnection $db): int => $db->update('UPDATE tasks.proc_records SET stage_id = ? WHERE id = ?', [$target, $record['id']]);

        $this->assertSqlState('42501', fn () => $this->tenantTx($this->freshRuntime(), static function (PostgresConnection $db) use ($update): void {
            $db->selectOne("SELECT pg_catalog.set_config('flexcrm.sp_stage_guard_token', repeat('a', 32), true)");
            $update($db);
        }));
        foreach ([$target, $entity['stages'][2]['id']] as $stage) {
            $this->assertSqlState('23514', fn () => $this->tenantTx($this->freshRuntime(), fn (PostgresConnection $db) =>
                $db->selectOne('SELECT tasks.proc_transition_record(?, ?, ?, ?, ?, ?)', [
                    $this->company, $entity['id'], $record['id'], $record['stage_id'], 1, $stage,
                ])));
        }
        $this->expectException(DirectStateMutationException::class);
        $this->tenantTx($this->runtime, $update);
    }
}
