<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\PurgeDriveWorker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Drives\DeleteDriveAction;
use Vaulter\Drive\Actions\Files\DeleteFileRevisionAction;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Actions\Trash\TrashNodeAction;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Data\Trash\TrashNodeInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;

require_once __DIR__.'/VaultAclDatabaseTestCase.php';

#[Group('live-postgres')]
final class LegalHoldAll5PathsAndPurgePreLookupTest extends VaultAclDatabaseTestCase
{
    public static function runtimePaths(): iterable
    {
        yield 'trash node' => ['node.trash'];
        yield 'purge node' => ['node.purge'];
        yield 'delete drive' => ['drive.delete'];
        yield 'delete revision' => ['revision.delete'];
    }

    #[DataProvider('runtimePaths')]
    public function testRealVaulterDeletionActionReturnsLocked(string $operation): void
    {
        $scope = FilesTestScope::forCompany((string) Str::uuid7());
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        try {
            $transaction->run($this->runtimeConnection(), $scope, function (Connection $db) use ($scope, $operation): void {
                ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $scope->scopeId);
                $node = (string) Str::uuid7();
                $revisionPath = $operation === 'revision.delete';
                self::seedNode($db, $scope->scopeId, $drive, $node, $root, $revisionPath ? 'file' : 'folder',
                    trashed: $operation === 'node.purge');

                $target = $drive;
                if ($revisionPath) {
                    $file = (string) Str::uuid7();
                    $target = (string) Str::uuid7();
                    $db->table('files.v_files')->insert(['id' => $file, 'tenant_id' => $scope->scopeId, 'node_id' => $node]);
                    $db->table('files.v_file_revisions')->insert([
                        'id' => $target, 'tenant_id' => $scope->scopeId, 'file_id' => $file, 'number' => 1,
                        'sha256' => str_repeat('a', 64), 'size_bytes' => 0, 'original_name' => 'fixture.txt',
                    ]);
                }
                self::seedHold($db, $scope->scopeId, self::placement($drive, $revisionPath ? 'file_revision' : 'drive', $target));
                $driveContext = DriveContext::system(Drive::query()->findOrFail($drive), 'legal-hold-test');
                $nodeModel = Node::query()->findOrFail($node);
                $this->app->make(VaulterDatabase::class)->write(fn () => match ($operation) {
                    'node.trash' => $this->app->make(TrashNodeAction::class)->execute($driveContext, new TrashNodeInput($nodeModel)),
                    'node.purge' => $this->app->make(PurgeNodeAction::class)->execute($driveContext, new PurgeNodeInput($nodeModel)),
                    'drive.delete' => $this->app->make(DeleteDriveAction::class)->execute($driveContext),
                    'revision.delete' => $this->app->make(DeleteFileRevisionAction::class)->execute($driveContext, $nodeModel, $target),
                });
            });
            self::fail('The Vaulter action accepted a held deletion.');
        } catch (NodeDeletionBlockedException $failure) {
            self::assertSame(423, $failure->httpStatus());
            self::assertStringContainsString($operation, $failure->getMessage());
            self::assertStringContainsString('legal_hold_active', $failure->getMessage());
        }
    }

    public function testWorkerSeesHeldDriveAndCompletesAnUnheldPurgeUnderForceRls(): void
    {
        $scope = FilesTestScope::forCompany((string) Str::uuid7());
        $db = $this->workerConnection();
        self::assertSame('office_files_worker', $db->scalar('SELECT current_user'));
        self::assertFalse($db->scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user'));
        self::assertSame(2, (int) $db->scalar("SELECT count(*) FROM pg_class WHERE relnamespace = 'files'::regnamespace
            AND relname IN ('v_drives', 'doc_legal_holds') AND relrowsecurity AND relforcerowsecurity"));

        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        [$held, $free] = $tx->run($db, $scope, static function (Connection $db) use ($scope): array {
            ['drive' => $held] = self::seedDrive($db, $scope->scopeId);
            ['drive' => $free] = self::seedDrive($db, $scope->scopeId, 'personal', 'org_user', FilesTestScope::ACTOR);

            return [$held, $free];
        });
        $this->app->make(LegalHoldRepository::class)->place($scope, self::placement($held, 'drive', $held));
        $tx->run($db, $scope, static fn (Connection $db) =>
            $db->table('files.v_drives')->whereIn('id', [$held, $free])->update(['status' => 'deleting']));
        self::assertNull($db->scalar("SELECT NULLIF(current_setting('flexcrm.company_id', true), '')"));
        $worker = $this->app->make(PurgeDriveWorker::class);
        $payload = PurgeDriveWorker::payload($scope, $held, $scope->scopeId);
        try {
            $worker->handle(array_diff_key($payload, ['tenant' => true]));
            self::fail('Worker accepted a job with a missing tenant.');
        } catch (LogicException $failure) {
            self::assertStringContainsString('trusted drive and tenant', $failure->getMessage());
        }
        try {
            $worker->handle($payload);
            self::fail('Worker accepted a held purge or treated the drive as absent.');
        } catch (NodeDeletionBlockedException $failure) {
            self::assertSame(423, $failure->httpStatus());
            self::assertStringContainsString('drive.purge', $failure->getMessage());
            self::assertStringContainsString('legal_hold_active', $failure->getMessage());
        }

        $freePayload = PurgeDriveWorker::payload($scope, $free, $scope->scopeId);
        $worker->handle($freePayload);
        $worker->handle($freePayload);
        $remaining = $tx->run($db, $scope, static fn (Connection $db): array => $db->table('files.v_drives')
            ->whereIn('id', [$held, $free])->pluck('id')->all());
        self::assertSame([$held], $remaining);
        self::assertNull($db->scalar("SELECT NULLIF(current_setting('vaulter.tenant_id', true), '')"));
    }

    public function testCrossDriveRehomeOfHeldNodeRendersLockedUnderRuntimeRls(): void
    {
        $scope = FilesTestScope::forCompany((string) Str::uuid7());
        try {
            $this->app->make(OfficeFilesTransactionContext::class)->run($this->runtimeConnection(), $scope,
                static function (Connection $db) use ($scope): void {
                    ['drive' => $source, 'root' => $root] = self::seedDrive($db, $scope->scopeId);
                    ['drive' => $destination, 'root' => $parent] = self::seedDrive($db, $scope->scopeId, 'personal', 'org_user', FilesTestScope::ACTOR);
                    $node = (string) Str::uuid7();
                    self::seedNode($db, $scope->scopeId, $source, $node, $root);
                    self::seedHold($db, $scope->scopeId, self::placement($source, 'node', $node));
                    $db->table('files.v_nodes')->where('id', $node)->update(['drive_id' => $destination, 'parent_id' => $parent]);
                });
            self::fail('PostgreSQL allowed a held node to change drives.');
        } catch (QueryException $failure) {
            self::assertSame('P0423', $failure->errorInfo[0] ?? null);
            $response = $this->app->make(ExceptionHandler::class)->render(Request::create('/api/vaulter/nodes/move', 'POST'), $failure);
            self::assertSame(423, $response->getStatusCode());
        }
    }

    private static function placement(string $drive, string $type, string $target): LegalHoldPlacement
    {
        return new LegalHoldPlacement($drive, $type, $target, 'fz402_art29', new DateTimeImmutable('2047-01-01T00:00:00Z'), 2040, 5);
    }

    private static function seedHold(Connection $db, string $company, LegalHoldPlacement $hold): void
    {
        $db->table('files.doc_legal_holds')->insert([
            'company_id' => $company, 'drive_id' => $hold->drive, 'target_type' => $hold->targetType,
            'target_id' => $hold->target, 'basis_code' => $hold->basis, 'reporting_year' => $hold->year,
            'retention_years' => $hold->retentionYears, 'hold_until' => $hold->until,
            'placed_by_user_id' => FilesTestScope::ACTOR,
        ]);
    }
}
