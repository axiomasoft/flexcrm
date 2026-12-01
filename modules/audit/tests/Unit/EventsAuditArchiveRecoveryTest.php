<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Testing\ModuleTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Actions\ArchiveExpiredAuditPartitionJob;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchiveCopy;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchives;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use RuntimeException;

final class EventsAuditArchiveRecoveryTest extends ModuleTestCase
{
    public function testUncertainRemotePutLeavesDetachedPartitionUntilVerifiedManifestExists(): void
    {
        $scope = Fixture::scope(company: null, role: null);
        $partition = new AuditPartition('sys_audit_log_2020_01');
        $plan = ['row_count' => '1', 'final_seal_seq' => '7', 'lock_until' => '2040-01-01T00:00:00.000000Z'];
        $manifest = null;
        $detached = false;
        $dropped = false;
        $stored = false;
        $payload = null;
        $archives = $this->createStub(AuditArchives::class);
        $archives->method('pending')->willReturnCallback(static function () use (&$detached, $partition): array {
            return $detached ? [$partition] : [];
        });
        $archives->method('prepare')->willReturn($plan);
        $archives->method('coverage')->willReturn(['row_count' => '1', 'final_seal_seq' => '7']);
        $archives->method('manifest')->willReturnCallback(static function () use (&$manifest): ?array {
            return $manifest;
        });
        $archives->method('record')->willReturnCallback(static function ($ctx, array $row) use (&$manifest): void {
            $manifest = $row;
        });
        $partitions = $this->createStub(AuditPartitions::class);
        $partitions->method('attached')->willReturnCallback(static function () use (&$detached, $partition): array {
            return $detached ? [] : [$partition];
        });
        $partitions->method('detach')->willReturnCallback(static function () use (&$detached): void {
            $detached = true;
        });
        $partitions->method('drop')->willReturnCallback(static function () use (&$dropped): void {
            $dropped = true;
        });
        $copy = $this->createStub(AuditArchiveCopy::class);
        $copy->method('copy')->willReturnCallback(static function () {
            $stream = tmpfile();
            fwrite($stream, 'sealed bytes');
            rewind($stream);

            return $stream;
        });
        $store = $this->createStub(AuditArchiveStorage::class);
        $store->method('store')->willReturnCallback(static function (string $key, $data, string $hash) use (&$stored): string {
            self::assertSame(hash('sha256', stream_get_contents($data)), $hash);
            if (!$stored) {
                $stored = true;
                throw new RuntimeException('Lost the S3 response after the object was committed.');
            }

            return 's3://audit-fixture/'.$key.'?versionId=test';
        });
        $store->method('verify')->willReturnCallback(static function (string $uri, string $sha, DateTimeImmutable $until): void {
            self::assertStringEndsWith('?versionId=test', $uri);
            self::assertSame(hash('sha256', 'sealed bytes'), $sha);
            self::assertSame('2040-01-01', $until->format('Y-m-d'));
        });
        $signer = $this->createStub(AuditSigner::class);
        $signer->method('sign')->willReturnCallback(static function (string $input) use (&$payload): array {
            $payload = $input;

            return ['signing_key_id' => 'test-key', 'ed25519_signature' => str_repeat('f', 128)];
        });
        $signer->method('verify')->willReturnCallback(static function ($id, $input) use (&$payload): bool {
            return $id === 'test-key' && $input === $payload;
        });
        $archive = new ArchiveExpiredAuditPartitionJob($archives, $partitions, $copy, $store, $signer,
            new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer())));

        try {
            $archive->handle($scope, 90);
            self::fail('The lost upload response must stop the initial operation.');
        } catch (RuntimeException $error) {
            self::assertSame('Lost the S3 response after the object was committed.', $error->getMessage());
        }
        self::assertTrue($detached);
        self::assertFalse($dropped);
        self::assertNull($manifest);
        self::assertSame(1, $archive->handle($scope, 90));
        self::assertNotNull($manifest);
        self::assertTrue($dropped);
    }
}
