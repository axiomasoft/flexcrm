<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions\RunDocxExchangeJob;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxClaim;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\UnsafeDocx;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\DocxQueue;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\ProcessSignedDocxJob;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignedDocxExchangeJobTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function sourceResults(): iterable
    {
        yield 'valid import' => [true];
        yield 'unsafe source at the worker' => [false];
    }

    #[DataProvider('sourceResults')]
    public function testTheSignedWorkerBindsTheTenantAndFinalizesOnlyTheClaimedLease(bool $safe): void
    {
        $scope = FilesTestScope::forCompany();
        $job = (string) Str::uuid7();
        $claim = new DocxClaim($job, (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), 'import');
        $output = (string) Str::uuid7();
        $tipTap = ['type' => 'doc', 'content' => []];
        $order = [];
        $verifiedScope = null;

        $jobs = $this->createMock(DocxExchangeJobs::class);
        $jobs->expects(self::once())->method('claim')->willReturnCallback(static function (ScopeContext $worker, string $id) use (
            $scope, $job, $claim, &$order, &$verifiedScope,
        ): DocxClaim {
            self::assertSame($job, $id);
            self::assertSame($scope->scopeId, $worker->scopeId);
            self::assertSame($scope->scopeId, $worker->extensionGucs['vaulter.tenant_id']);
            self::assertSame($scope->binding?->identityKey(), $worker->binding?->identityKey());
            self::assertNull($worker->actorId);
            $verifiedScope = $worker;
            $order[] = 'claimed';

            return $claim;
        });
        $jobs->expects(self::once())->method('finish')->willReturnCallback(static function (
            ScopeContext $worker, DocxClaim $lease, ?string $blob, ?string $error
        ) use ($claim, $output, $safe, &$order, &$verifiedScope): void {
            self::assertSame($verifiedScope, $worker);
            self::assertSame($claim->token, $lease->token);
            self::assertSame($safe ? $output : null, $blob);
            self::assertSame($safe ? null : 'unsafe_docx', $error);
            $order[] = 'finished';
        });
        $artifacts = $this->createMock(DocxArtifactStore::class);
        $artifacts->expects(self::once())->method('read')->willReturnCallback(static function (
            ScopeContext $worker, string $blob
        ) use ($claim, &$order, &$verifiedScope): string {
            self::assertSame($verifiedScope, $worker);
            self::assertSame($claim->source, $blob);
            $order[] = 'read';

            return 'test archive';
        });
        $artifacts->expects($safe ? self::once() : self::never())->method('store')->willReturnCallback(static function (
            ScopeContext $worker, string $drive, string $id, string $bytes, string $mime
        ) use ($output, $claim, $tipTap, &$order, &$verifiedScope): string {
            self::assertSame($verifiedScope, $worker);
            self::assertSame([$claim->drive, $claim->job, json_encode($tipTap), 'application/json'], [$drive, $id, $bytes, $mime]);
            $order[] = 'stored';

            return $output;
        });
        $cli = $this->createMock(DocxExchangePort::class);
        $cli->expects(self::once())->method('import')->willReturnCallback(static function (string $id, string $bytes) use ($job, $tipTap, $safe, &$order): array {
            self::assertSame([$job, 'test archive'], [$id, $bytes]);
            $order[] = 'converted';
            if (!$safe) {
                throw new UnsafeDocx();
            }

            return $tipTap;
        });

        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($database);
        $secrets = sys_get_temp_dir().'/p55-queue-'.Str::uuid7();
        mkdir($secrets, 0700);
        $keyring = $secrets.'/queue-hmac.json';
        file_put_contents($keyring, json_encode(['active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR));
        try {
            $registry = new QueueRegistry(new FileSecrets($secrets), $hygiene);
            $handler = new ProcessSignedDocxJob(new RunDocxExchangeJob($jobs, $artifacts, $cli));
            $registry->register(DocxQueue::TYPE, $handler->handle(...));
            $queue = new DocxQueue($registry, $this->createStub(Factory::class), new Repository());
            $boundary = new QueueContextBoundary($registry, $hygiene);
            $envelope = $queue->prepare($scope, $job);
            try {
                $boundary->run(str_replace($job, (string) Str::uuid7(), $envelope));
                self::fail('A tampered job reached the worker.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $order);
            }
            $boundary->run($envelope);
            self::assertSame($safe ? ['claimed', 'read', 'converted', 'stored', 'finished'] : ['claimed', 'read', 'converted', 'finished'], $order);
        } finally {
            unlink($keyring);
            rmdir($secrets);
        }
    }
}
