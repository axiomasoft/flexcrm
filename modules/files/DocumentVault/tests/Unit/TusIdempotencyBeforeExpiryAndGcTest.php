<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Application\Gc\Actions\DeleteExpiredBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CommitScannedBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\ScanStagedUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Contracts\TusStaging;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Application\Actions\CompleteVaultUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CompleteVaultUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\TusIdempotencyRegistry;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusUploadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaultTransaction;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vaulter\Drive\Access\Drivers\DatabasePermissionDriver;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\Drive\Enums\Uploads\UploadStatus;

final class TusIdempotencyBeforeExpiryAndGcTest extends TestCase
{
    private const UPLOAD = '0194f3a0-0005-7000-8000-00000000000a';

    public function testReplayReturnsReceiptWithoutReadingOrScanningBytes(): void
    {
        VaultDatabaseFixture::run($this, function (Application $app, Connection $db): void {
            $receipt = ['node_id' => VaultDatabaseFixture::NODE, 'revision_id' => VaultDatabaseFixture::REVISION];
            $request = $this->expiredUpload($db, 'commit-key', UploadStatus::Committed, [
                'result_node_id' => $receipt['node_id'],
                'result_revision_id' => $receipt['revision_id'],
                'assembled_blob_id' => VaultDatabaseFixture::BLOB,
                'result_blob_id' => VaultDatabaseFixture::BLOB,
            ]);
            $app->make(TusIdempotencyRegistry::class)->store($db, FilesTestScope::forCompany(), self::UPLOAD, 'commit-key', $receipt);

            $output = $this->actionHandler($app, $request)->execute(
                new CompleteVaultUploadInput(self::UPLOAD, 'commit-key'),
                $this->operationContext('commit-key'),
            );

            self::assertSame($receipt, $output->payload);
        });
    }

    public function testNewExpiredUploadReturnsNonRetryable422(): void
    {
        VaultDatabaseFixture::run($this, function (Application $app, Connection $db): void {
            $request = $this->expiredUpload($db, 'new-key', UploadStatus::Initiated);
            $handler = $this->actionHandler($app, $request);
            $response = (new FilesHttpBoundary())->handle(
                $request,
                fn () => new \Illuminate\Http\JsonResponse($handler->execute(
                    new CompleteVaultUploadInput(self::UPLOAD, 'new-key'),
                    $this->operationContext('new-key'),
                )->payload),
            );

            self::assertSame(422, $response->getStatusCode());
            $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('files.upload_session_expired', $problem['error_code']);
            self::assertSame('upload_session_expired', $problem['legacy_error_code']);
            self::assertFalse($problem['retryable']);
        });
    }

    public function testGcRejectsGraceEquality(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BlobRetention(216, 217);
    }

    public function testGcRejectsYoungerBlobAndFutureDeleteDeadline(): void
    {
        $now = new DateTimeImmutable('2026-01-20T12:00:00Z');
        $retention = new BlobRetention(217, 217);
        self::assertFalse($retention->permitsDelete($now, $now->modify('-1 second'), $now->modify('-216 hours')));
        self::assertFalse($retention->permitsDelete($now, $now, $now->modify('-218 hours')));
        self::assertTrue($retention->permitsDelete($now, $now->modify('-1 second'), $now->modify('-217 hours')));
    }

    public function testGcFinalizesOnlyAfterStorageConfirmsAbsence(): void
    {
        $scope = FilesTestScope::vault();
        $now = new DateTimeImmutable();
        $blob = new BlobDeletion('id', 'key', 'vaulter_s3', 'version');
        $calls = [];
        $repo = $this->createMock(BlobGcRepository::class);
        $repo->expects(self::once())->method('claim')->with($scope, 'id', $now)->willReturnCallback(static function () use (&$calls, $blob) {
            $calls[] = 'phase-1-committed';

            return $blob;
        });
        $repo->expects(self::once())->method('finish')->with($scope, $blob)->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'phase-3-committed';

            return true;
        });
        $objects = $this->createMock(BlobObjectDeletion::class);
        $objects->expects(self::once())->method('delete')->with($blob)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'object-delete';
        });
        $objects->expects(self::once())->method('exists')->with($blob)->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'object-absent';

            return false;
        });
        self::assertTrue((new DeleteExpiredBlobAction($repo, $objects))->execute($scope, 'id', $now));
        self::assertSame(['phase-1-committed', 'object-delete', 'object-absent', 'phase-3-committed'], $calls);
    }

    public function testGcRetainsIntentIfObjectIsStillVisible(): void
    {
        $repo = $this->createMock(BlobGcRepository::class);
        $repo->method('claim')->willReturn(new BlobDeletion('id', 'key', 'vaulter_s3', 'version'));
        $repo->expects(self::never())->method('finish');
        $objects = $this->createStub(BlobObjectDeletion::class);
        $objects->method('exists')->willReturn(true);

        self::assertFalse((new DeleteExpiredBlobAction($repo, $objects))->execute(FilesTestScope::vault(), 'id', new DateTimeImmutable()));
    }

    private function expiredUpload(Connection $db, string $key, UploadStatus $status, array $result = []): Request
    {
        $db->table('v_drives')->where('id', VaultDatabaseFixture::DRIVE)->update(['profile' => 'personal', 'owner_type' => 'org_user']);
        $db->table('v_nodes')->where('id', VaultDatabaseFixture::NODE)->update(['profile' => 'personal']);
        $db->table('v_upload_sessions')->insert($result + [
            'id' => self::UPLOAD,
            'upload_id' => self::UPLOAD,
            'tenant_id' => FilesTestScope::COMPANY,
            'drive_id' => VaultDatabaseFixture::DRIVE,
            'target_node_id' => VaultDatabaseFixture::NODE,
            'created_by' => FilesTestScope::ACTOR,
            'status' => $status->value,
            'expires_at' => new DateTimeImmutable('-1 hour'),
            'total_size_bytes' => 7,
            'received_bytes' => 7,
        ]);
        // The project scope check addresses the schema explicitly. Mirror the SQLite fixture
        // after populating this upload, including receipts for expired replays.
        $db->statement('CREATE TABLE files.v_upload_sessions AS SELECT * FROM main.v_upload_sessions');
        $db->statement('CREATE TABLE files.v_drives AS SELECT * FROM main.v_drives');
        $request = Request::create('/api/v1/files/uploads/complete', 'POST', ['upload_id' => self::UPLOAD]);
        $request->headers->set('Idempotency-Key', $key);
        $request->attributes->set(ScopeContext::class, FilesTestScope::forCompany());
        $request->setUserResolver(static fn () => (new User())->setKeyType('string')->forceFill(['id' => FilesTestScope::ACTOR]));

        return $request;
    }

    private function actionHandler(Application $app, Request $request): CompleteVaultUploadAction
    {
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap(['user' => User::class]);
        $driver = $this->createStub(PermissionDriver::class);
        $driver->method('override')->willReturn(Effect::Allow);
        $app->instance(DatabasePermissionDriver::class, $driver);
        $app->instance(\FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\EnumeratingAzGuardPermissionDriver::class, $driver);
        $app->instance(PermissionDriver::class, $driver);

        $transaction = $this->createMock(VaultTransaction::class);
        $transaction->expects(self::exactly(2))->method('run')->willReturnCallback(
            static fn (Connection $db, ScopeContext $scope, callable $work): mixed => $db->transaction(static fn () => $work($db)),
        );
        $app->instance(VaultTransaction::class, $transaction);
        $uploads = $app->make(TusUploadRepository::class);
        self::assertInstanceOf(VaulterTusUploadRepository::class, $uploads);

        /** @var \Illuminate\Contracts\Auth\Access\Authorizable&\Illuminate\Contracts\Auth\Authenticatable $actor */
        $actor = $request->user();

        return new CompleteVaultUploadAction(
            $this->action($uploads),
            new FilesExecutionScope(FilesTestScope::forCompany(), $actor, vaultScope: FilesTestScope::vault()),
        );
    }

    private function operationContext(string $key): OperationContext
    {
        $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

        return new OperationContext(
            accountId: $zero,
            activeCompanyId: $zero,
            companyMode: 'company',
            visibleCompanyIds: [$zero->toString()],
            actorUserId: $zero,
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: $zero,
            idempotencyKey: $key,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    private function action(TusUploadRepository $uploads): CompleteTusUploadAction
    {
        $staging = $this->createMock(TusStaging::class);
        $staging->expects(self::never())->method('open');
        $scanner = $this->createMock(UploadScanner::class);
        $scanner->expects(self::never())->method('inspect');
        $storage = $this->createMock(BlobUploadRepository::class);
        $storage->expects(self::never())->method('reserve');

        return new CompleteTusUploadAction($uploads, $staging, new ScanStagedUploadAction($scanner), new CommitScannedBlobAction(
            $storage,
            $this->createStub(EncryptedObjectWriter::class),
            $this->createStub(ContentAddressStore::class),
            $this->createStub(VaultKeyManagement::class),
        ));
    }
}
