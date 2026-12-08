<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\PostgresConnection;

require_once __DIR__.'/SmartProcessPostgresTestCase.php';

final class SmartProcessTariffAndRlsTest extends SmartProcessPostgresTestCase
{
    public function testSoloDisablesCreationForSuperAdmin(): void
    {
        $this->featureEnabled = false;
        $this->limit = '0';
        $response = $this->dispatch('POST', '/entities', ['slug' => 'solo_item', 'name' => 'Solo item']);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('tariff_feature_disabled', json_decode((string) $response->getContent(), true)['error_code']);
    }

    public function testSmbProRejectsSixthEntityAndArchiveReleasesCapacity(): void
    {
        $this->limit = '5';
        for ($i = 1; $i <= 5; ++$i) {
            $this->createEntity('smb_'.$i);
        }
        $input = ['slug' => 'smb_6', 'name' => 'Sixth'];
        $response = $this->dispatch('POST', '/entities', $input);
        self::assertSame(402, $response->getStatusCode());
        self::assertSame('quota_exceeded', json_decode((string) $response->getContent(), true)['error_code']);
        self::assertSame(204, $this->dispatch('DELETE', '/entities/smb_1')->getStatusCode());
        $this->data($this->dispatch('POST', '/entities', $input), 201);
    }

    public function testDisablingCustomCreationPreservesExistingOperations(): void
    {
        $this->createEntity('existing');
        $record = $this->data($this->dispatch('POST', '/existing/records', ['title' => 'Existing record']), 201);
        $this->featureEnabled = false;
        $this->limit = '0';
        self::assertSame($record['id'], $this->data($this->dispatch('GET', '/existing/records/'.$record['id']), 200)['id']);
        self::assertSame(204, $this->dispatch('DELETE', '/entities/existing')->getStatusCode());
    }

    public function testRuntimeCannotReadAnotherCompanyRecordsOrProjections(): void
    {
        $this->createEntity('scoped', [
            ['key' => 'label', 'type' => 'string', 'is_indexed' => true],
            ['key' => 'amount', 'type' => 'integer', 'is_indexed' => true],
            ['key' => 'scheduled', 'type' => 'date', 'is_indexed' => true],
            ['key' => 'assigned', 'type' => 'user_ref', 'is_indexed' => true],
        ]);
        $record = $this->data($this->dispatch('POST', '/scoped/records', [
            'title' => 'Company only',
            'data' => ['label' => 'scoped', 'amount' => 1, 'scheduled' => '2025-01-01', 'assigned' => $this->actor],
        ]), 201);
        self::assertSame([1, 1, 1, 1], $this->projectionCounts($record['id']));

        $other = UuidV7::generate();
        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($record): void {
            self::assertSame(0, $db->table('tasks.proc_records')->where('id', $record['id'])->count());
            foreach (['text', 'num', 'ts', 'uuid'] as $type) {
                self::assertSame(0, $db->table('tasks.proc_idx_'.$type)->where('owner_id', $record['id'])->count());
            }
        }, company: $other);
    }
}
