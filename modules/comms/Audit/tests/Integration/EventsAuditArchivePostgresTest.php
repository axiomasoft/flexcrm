<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Actions\ArchiveExpiredAuditPartitionJob;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleSealer;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Contracts\AuditAnchor;
use FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditArchiveCopy;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditArchives;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditLog;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditPartitions;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditSeals;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

#[Group('postgres')]
final class EventsAuditArchivePostgresTest extends ServiceComponentTestCase
{
    public function testArchiveCopiesSealedJsonlWhileTheActiveMonthReceivesTwoHundredInsertsPerSecond(): void
    {
        $runtime = $this->runtimeConnection();
        $row = $runtime->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($row);
        $binding = new TenantBindingExpectation($row->resource_ref, $row->incarnation, $row->recovery_generation, $row->protocol, $row->owner_id);
        $scope = Fixture::scope($binding, null, null);
        $maintenance = $this->maintenance($runtime);
        $canonical = new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer()));
        $partition = new AuditPartition('sys_audit_log_2020_11');
        $this->seed($maintenance, $scope, $partition, $canonical);

        $archives = new PgAuditArchives($maintenance);
        $partitions = new PgAuditPartitions($maintenance);
        $seals = new PgAuditSeals($maintenance);
        $signer = $this->signer();
        $anchor = $this->createStub(AuditAnchor::class);
        $anchor->method('anchor')->willReturn('test-transparency-anchor');
        $sealer = new AuditMerkleSealer(new PgAuditLog($maintenance, $canonical), $seals, $partitions, $signer, $anchor, $canonical);
        self::assertTrue($sealer->seal($scope));

        $storage = $this->createMock(AuditArchiveStorage::class);
        $storage->expects($this->once())->method('store')->willReturnCallback(static function (
            string $key, $data, string $hash, DateTimeImmutable $until,
        ): string {
            self::assertStringEndsWith('/sys_audit_log_2020_11.jsonl.zst', $key);
            $compressed = stream_get_contents($data);
            self::assertSame(hash('sha256', $compressed), $hash);
            $decode = new Process(['zstd', '-q', '-d', '-c'], input: $compressed);
            $decode->mustRun();
            $lines = explode("\n", trim($decode->getOutput()));
            self::assertCount(1, $lines);
            $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
            self::assertEquals(AuditRedactor::CHANGE, $record['after_diff']);
            self::assertArrayHasKey('proof', $record);

            return 's3://audit-locked-fixture/'.$key.'?versionId=test-version';
        });
        $storage->expects($this->once())->method('verify');
        $job = new ArchiveExpiredAuditPartitionJob($archives, $partitions,
            new PgAuditArchiveCopy($maintenance, new AuditMerkleVerifier($canonical, $signer)), $storage, $signer, $canonical);
        $writer = new Process([PHP_BINARY, __DIR__.'/../Support/archive-writer.php'],
            input: json_encode(['connection' => $runtime->getConfig(), 'binding' => (array) $binding], JSON_THROW_ON_ERROR), timeout: 20);
        $writer->start();
        try {
            self::assertTrue($writer->waitUntil(static fn (string $type, string $output): bool =>
                $type === Process::OUT && str_contains($output, 'ready')));
            self::assertTrue($writer->isRunning());
            self::assertSame(1, $job->handle($scope, 90));
            self::assertSame(0, $writer->wait(), $writer->getErrorOutput());
            self::assertStringContainsString("800\n", $writer->getOutput());
            self::assertSame('missing', $partitions->state($partition));
            $manifest = $archives->manifest($scope, $partition);
            self::assertSame('1', $manifest['row_count']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $manifest['sha256_zstd_jsonl']);
        } finally {
            $writer->stop(0);
        }
    }

    private function maintenance(Connection $runtime): Connection
    {
        $password = getenv('TEST_AUDIT_MAINTENANCE_PASSWORD');
        self::assertIsString($password, 'TEST_AUDIT_MAINTENANCE_PASSWORD must identify the isolated qualification role.');
        $config = $runtime->getConfig();
        unset($config['url'], $config['name']);
        $db = $this->app->make(DatabaseManager::class)->connectUsing('audit-maintenance',
            array_replace($config, ['username' => 'comms_social_maintenance', 'password' => $password]), true);
        self::assertSame('comms_social_maintenance', $db->scalar('SELECT current_user'));
        self::assertSame('comms_social_maintenance', $db->scalar(
            "SELECT pg_get_userbyid(relowner) FROM pg_class WHERE oid = 'audit.sys_audit_log'::regclass",
        ));

        return $db;
    }

    private function seed(Connection $db, \FlexChassis\Kernel\Scope\ScopeContext $scope, AuditPartition $partition,
        AuditCanonicalRow $canonical): void
    {
        $name = $partition->name;
        $db->unprepared(<<<SQL
            CREATE TABLE audit.{$name} PARTITION OF audit.sys_audit_log FOR VALUES FROM ('2020-11-01T00:00:00Z') TO ('2020-12-01T00:00:00Z');
            ALTER TABLE audit.{$name} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE audit.{$name} FORCE ROW LEVEL SECURITY;
            CREATE POLICY test_read ON audit.{$name} FOR SELECT TO comms_social_maintenance USING (true);
            CREATE POLICY test_seed ON audit.{$name} FOR INSERT TO comms_social_maintenance WITH CHECK (true);
            SQL);
        TenantSqlTransaction::run($db, $scope, function () use ($db, $name, $canonical): void {
            $row = (new AuditRedactor())->redact(Fixture::input(), null, Fixture::ENTITY, ['type' => 'system'], null) + [
                'id' => Fixture::ENTITY, 'created_at' => '2020-11-15T12:00:00.000000Z',
                'seq' => $db->scalar("SELECT nextval('audit.sys_audit_log_seq_seq')::text"),
                'tx_id' => $db->scalar('SELECT pg_current_xact_id()::text'),
            ];
            $db->insert(<<<SQL
                INSERT INTO audit.{$name} (id, seq, created_at, tx_id, actor_json, action, entity_type, entity_id,
                    before_diff, after_diff, operation_id, leaf_hash)
                OVERRIDING SYSTEM VALUE VALUES (?, ?, ?, ?::xid8, ?::jsonb, ?, ?, ?, ?::jsonb, ?::jsonb, ?, decode(?, 'hex'))
                SQL, [
                $row['id'], $row['seq'], $row['created_at'], $row['tx_id'], json_encode($row['actor_json'], JSON_THROW_ON_ERROR),
                $row['action'], $row['entity_type'], $row['entity_id'], json_encode($row['before_diff'], JSON_THROW_ON_ERROR),
                json_encode($row['after_diff'], JSON_THROW_ON_ERROR), $row['operation_id'], bin2hex($canonical->leaf($row)),
            ]);
        });
        $db->statement("DROP POLICY test_seed ON audit.{$name}");
    }

    private function signer(): AuditSigner
    {
        $keyPair = sodium_crypto_sign_seed_keypair(str_repeat("\x11", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $signer = $this->createStub(AuditSigner::class);
        $signer->method('sign')->willReturnCallback(static fn (string $head): array => [
            'signing_key_id' => 'qualification', 'ed25519_signature' => bin2hex(sodium_crypto_sign_detached(
                $head, sodium_crypto_sign_secretkey($keyPair),
            )),
        ]);
        $signer->method('verify')->willReturnCallback(static fn (string $id, string $head, string $sig): bool =>
            $id === 'qualification' && sodium_crypto_sign_verify_detached(sodium_hex2bin($sig), $head, sodium_crypto_sign_publickey($keyPair)));

        return $signer;
    }
}
