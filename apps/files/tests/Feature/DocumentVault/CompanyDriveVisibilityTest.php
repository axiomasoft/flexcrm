<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusSessionReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ScopeVaulterDeletion;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Content\ScanPolicyResolver;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Enums\Cas\ScanMode;

require_once __DIR__.'/WorkspaceDriveIsolationTest.php';

final class CompanyDriveVisibilityTest extends WorkspaceDriveCase
{
    public function testNewRoutesRejectForeignCompanyAndRevokeRecentMarks(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root] = $this->drive('workspace-marker-own', 'company', 'org_company', $this->company);
            [$foreign, $foreignRoot] = $this->drive('workspace-marker-foreign', 'company', 'org_company', $this->parent, $this->parent);
            $page = $this->surface('/api/v1/files/drive-page?driveId='.$foreign);
            self::assertContains($page->getStatusCode(), [403, 404]);
            self::assertStringNotContainsString('workspace-marker', $page->getContent());
            $node = $this->surface('/api/vaulter/v1/nodes/'.$foreignRoot);
            self::assertContains($node->getStatusCode(), [403, 404]);
            self::assertStringNotContainsString('workspace-marker', $node->getContent());
            $this->admin->statement(<<<'SQL'
                INSERT INTO files.v_nodes(id, tenant_id, drive_id, parent_id, profile, kind, name, name_key)
                SELECT uuidv7(), ?, ?, ?, 'company', 'folder', 'folder-' || i, 'folder-' || i FROM generate_series(1, 102) AS i
                SQL, [$this->company, $drive, $root]);
            $nodes = $this->admin->table('files.v_nodes')->where('drive_id', $drive)->whereNotNull('parent_id')->orderBy('id')->pluck('id');
            foreach ($nodes->take(100) as $index => $id) {
                $this->admin->table('files.recent_nodes')->insert([
                    'company_id' => $this->company, 'actor_id' => $this->actor, 'node_id' => $id,
                    'opened_at' => $this->admin->raw($index === 0 ? "statement_timestamp() - interval '90 days'" : "statement_timestamp() - interval '1 day'"),
                ]);
            }
            $otherActor = UuidV7::generate();
            $this->admin->table('files.recent_nodes')->insert([
                ['company_id' => $this->company, 'actor_id' => $otherActor, 'node_id' => $nodes[0], 'opened_at' => now()],
                ['company_id' => $this->parent, 'actor_id' => $this->actor, 'node_id' => $foreignRoot, 'opened_at' => now()],
            ]);
            $rls = $this->surface('/api/v1/files/recent?limit=1', inspect: function (FilesDrivePrincipal $current) use ($otherActor, $foreignRoot): void {
                $transaction = $this->app->make(OfficeFilesTransactionContext::class);
                $db = $this->app['db']->connection('pgsql');
                $transaction->run($db, $current->scope, function (Connection $db) use ($otherActor, $foreignRoot): void {
                    self::assertSame('office_files_runtime', $db->scalar('SELECT session_user', [], false));
                    self::assertSame(0, $db->table('files.recent_nodes')->where('actor_id', $otherActor)->count());
                    self::assertSame(0, $db->table('files.recent_nodes')->where('company_id', $this->parent)->count());
                    self::assertSame(0, $db->table('files.recent_nodes')->where('node_id', $foreignRoot)->count());
                });
                try {
                    $transaction->run($db, $current->scope, function (Connection $db) use ($otherActor, $foreignRoot): void {
                        $db->table('files.recent_nodes')->insert(['company_id' => $this->company, 'actor_id' => $otherActor,
                            'node_id' => $foreignRoot, 'opened_at' => now()]);
                    });
                    self::fail('A runtime write crossed the actor RLS boundary.');
                } catch (QueryException $error) {
                    self::assertSame('42501', $error->errorInfo[0]);
                }
            });
            self::assertSame(200, $rls->getStatusCode(), $rls->getContent());
            $path = '/api/v1/files/recent?limit=1';
            $recent = $this->surface($path);
            self::assertSame(200, $recent->getStatusCode(), $recent->getContent());
            $first = json_decode($recent->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['items', 'nextCursor'], array_keys($first));
            self::assertNotEmpty($first['nextCursor']);
            $this->switchRole($this->secondRole);
            self::assertSame(422, $this->surface($path.'&cursor='.$first['nextCursor'], role: $this->secondRole)->getStatusCode());
            self::assertSame(200, $this->surface($path, role: $this->secondRole)->getStatusCode());
            $this->switchRole($this->role);
            $all = $this->surface('/api/v1/files/recent?limit=100');
            self::assertSame(200, $all->getStatusCode(), $all->getContent());
            self::assertCount(99, json_decode($all->getContent(), true, flags: JSON_THROW_ON_ERROR)['items']);
            $new = $nodes[100];
            $mark = '/api/v1/files/nodes/'.$new.'/record-view';
            $key = UuidV7::generate();
            $connection = $this->admin->getConfig();
            $lock = new \PDO('pgsql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'],
                $connection['username'], $connection['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $lock->beginTransaction();
            try {
                $query = $lock->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))');
                self::assertTrue($query->execute(['files.recent:'.$this->company.':'.$this->actor]));
                self::assertSame(409, $this->surface($mark, 'POST', [], $key)->getStatusCode());
            } finally {
                $lock->rollBack();
            }
            $recorded = $this->surface($mark, 'POST', [], $key);
            self::assertSame(204, $recorded->getStatusCode());
            self::assertSame('', $recorded->getContent());
            $marked = $this->admin->table('files.recent_nodes')->where('node_id', $new)->first();
            self::assertNotNull($marked);
            self::assertSame(204, $this->surface($mark, 'POST', [], $key)->getStatusCode());
            self::assertSame($marked->opened_at, $this->admin->table('files.recent_nodes')->where('node_id', $new)->value('opened_at'));
            self::assertSame(100, $this->admin->table('files.recent_nodes')->where('company_id', $this->company)->where('actor_id', $this->actor)->count());
            self::assertSame(409, $this->surface('/api/v1/files/nodes/'.$nodes[101].'/record-view', 'POST', [], $key)->getStatusCode());
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            $after = $this->surface('/api/v1/files/recent?limit=100');
            self::assertSame(200, $after->getStatusCode(), $after->getContent());
            self::assertSame([], json_decode($after->getContent(), true, flags: JSON_THROW_ON_ERROR)['items']);
            self::assertContains($this->surface($mark, 'POST', [], $key)->getStatusCode(), [403, 404]);
            self::assertContains($this->surface($path.'&cursor='.$first['nextCursor'])->getStatusCode(), [403, 422]);
        });
    }

    public function testSignedDownloadStreamsCurrentCleanBlobAfterScopeCleanup(): void
    {
        $this->withWorkspace(function (): void {
            $this->inspectorPermissions();
            [$drive, $root] = $this->drive('Shared download', 'company', 'org_company', $this->company);
            [$foreignDrive, $foreignRoot] = $this->drive('Foreign download', 'company', 'org_company', $this->parent, $this->parent);
            $bytes = 'signed-drive-download';
            $oldBytes = 'previous-version';
            [$node, $oldBlob, $oldRevision] = $this->seedCleanDownload($this->company, $drive, $root, $oldBytes);
            [, $blob, $revision] = $this->seedCleanDownload($this->company, $drive, $root, $bytes, $node);
            [$sibling, , $siblingRevision] = $this->seedCleanDownload($this->company, $drive, $root, 'sibling');
            [$foreignNode, , $foreignRevision] = $this->seedCleanDownload($this->parent, $foreignDrive, $foreignRoot, 'foreign-download');
            // Only the final byte reader is local to the test. The complete owner
            // admission, revision selection, scan evidence and ACL are real.
            $reader = new class($this->app['db'], $this->app->make(TenantRuntime::class), [
                $blob->id => [$blob, $bytes], $oldBlob->id => [$oldBlob, $oldBytes],
            ]) implements BlobReader {
                public int $opens = 0;

                public function __construct(
                    private readonly DatabaseManager $database,
                    private readonly TenantRuntime $runtime,
                    private readonly array $expected,
                ) {}

                public function open(VaultBlob $blob): mixed
                {
                    \PHPUnit\Framework\Assert::assertArrayHasKey($blob->id, $this->expected);
                    [$expected, $bytes] = $this->expected[$blob->id];
                    \PHPUnit\Framework\Assert::assertEquals($expected, $blob);
                    \PHPUnit\Framework\Assert::assertSame(ContextKind::Missing, $this->runtime->current()->kind);
                    foreach ($this->database->getConnections() as $connection) {
                        \PHPUnit\Framework\Assert::assertSame(0, $connection->transactionLevel());
                        $pdo = $connection->getRawPdo();
                        if ($pdo instanceof \PDO) {
                            \PHPUnit\Framework\Assert::assertFalse($pdo->inTransaction());
                        }
                    }
                    $this->opens++;
                    $stream = fopen('php://temp', 'w+b');
                    fwrite($stream, $bytes);
                    rewind($stream);

                    return $stream;
                }
            };
            $this->app->instance(BlobReader::class, $reader);
            $send = static function (Response $response): string {
                ob_start();
                try {
                    $response->sendContent();

                    return (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            };
            $url = static fn (string $file, string $version) => '/api/vaulter/v1/files/'.$file.'/revisions/'.$version.'/download';
            $head = '/api/vaulter/v1/files/'.$node.'/download';
            $pinned = $url($node, $oldRevision);
            $responses = [];
            foreach ([$head => $bytes, $pinned => $oldBytes] as $path => $expectedBytes) {
                $opened = $reader->opens;
                $full = $this->surface($path);
                self::assertSame(200, $full->getStatusCode(), $full->getContent() ?: '');
                self::assertInstanceOf(StreamedResponse::class, $full);
                self::assertSame($opened, $reader->opens);
                self::assertSame((string) strlen($expectedBytes), $full->headers->get('Content-Length'));
                self::assertTrue($full->headers->hasCacheControlDirective('private'));
                self::assertTrue($full->headers->hasCacheControlDirective('no-store'));
                self::assertNull($full->headers->get('Location'));
                self::assertSame('attachment', $full->headers->get('Content-Disposition'));
                self::assertSame($expectedBytes, $send($full));
                self::assertSame($opened + 1, $reader->opens);
                $range = $this->surface($path, extraHeaders: ['HTTP_RANGE' => 'bytes=2-6']);
                self::assertSame(206, $range->getStatusCode());
                self::assertSame('bytes 2-6/'.strlen($expectedBytes), $range->headers->get('Content-Range'));
                self::assertSame('5', $range->headers->get('Content-Length'));
                self::assertSame($opened + 1, $reader->opens);
                self::assertSame(substr($expectedBytes, 2, 5), $send($range));
                self::assertSame($opened + 2, $reader->opens);
                $invalid = $this->surface($path, extraHeaders: ['HTTP_RANGE' => 'bytes=100-200']);
                self::assertSame(416, $invalid->getStatusCode());
                self::assertSame('bytes */'.strlen($expectedBytes), $invalid->headers->get('Content-Range'));
                self::assertSame('', $send($invalid));
                self::assertSame($opened + 2, $reader->opens);
                array_push($responses, $full, $range, $invalid);
            }
            foreach ([
                $url($node, $siblingRevision), $url($sibling, $oldRevision), $url($node, UuidV7::generate()),
                $url($node, $foreignRevision), $url($foreignNode, $foreignRevision), '/api/vaulter/v1/files/'.$foreignNode.'/download',
            ] as $invalidPath) {
                $foreign = $this->surface($invalidPath);
                self::assertContains($foreign->getStatusCode(), [403, 404]);
                $responses[] = $foreign;
            }
            // Revoking evidence for one revision never redirects a pinned link to the clean head.
            foreach ([$pinned => $oldRevision, $head => $revision] as $path => $id) {
                $evidence = $this->admin->table('files.v_scan_evidence')->where('revision_id', $id);
                $evidence->update(['revoked_at' => now(), 'revocation_reason' => 'fixture revocation']);
                $unclean = $this->surface($path);
                self::assertSame(423, $unclean->getStatusCode());
                self::assertSame('files.content_unavailable', json_decode($unclean->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
                $responses[] = $unclean;
                $evidence->update(['revoked_at' => null, 'revocation_reason' => null]);
            }
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            foreach ([$head, $pinned] as $path) {
                $denied = $this->surface($path);
                self::assertContains($denied->getStatusCode(), [403, 404]);
                $responses[] = $denied;
            }
            self::assertSame(4, $reader->opens);
            foreach ($responses as $response) {
                if ($response->getStatusCode() >= 400) {
                    self::assertNotInstanceOf(StreamedResponse::class, $response);
                }
                self::assertNull($response->headers->get('Location'));
                $public = json_encode($response->headers->all(), JSON_THROW_ON_ERROR).($response->getContent() ?: '');
                foreach ([$blob, $oldBlob] as $secret) {
                    self::assertStringNotContainsString($secret->storageKey, $public);
                    self::assertStringNotContainsString($secret->wrappedKey, $public);
                    self::assertStringNotContainsString($secret->keyId, $public);
                }
            }
        });
    }

    private function inspectorPermissions(bool $write = false): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $grants = $catalog['presets']['system.account_owner']['grants'];
        foreach ($write ? ['files.objects.read', 'files.objects.write'] : ['files.objects.read'] as $permission) {
            $policy = json_encode($grants[$permission]['field_policy'], JSON_THROW_ON_ERROR);
            self::assertSame(1, $this->admin->table('access.role_permissions')->where('role_id', $this->role)
                ->where('permission_key', $permission)->update(['field_policy_json' => $policy, 'fls_overrides' => $policy]));
        }
    }

    /** @return array{string,VaultBlob,string} */
    private function seedCleanDownload(string $company, string $drive, string $root, string $bytes, ?string $existing = null): array
    {
        $node = $existing ?? UuidV7::generate();
        $previous = $this->admin->table('files.v_files')->where('tenant_id', $company)->where('node_id', $node)->first();
        self::assertSame($existing !== null, $previous !== null);
        $file = $previous?->id ?? UuidV7::generate();
        $number = ($previous?->revision_count ?? 0) + 1;
        $sequence = (int) $this->admin->table('files.v_drives')->where('id', $drive)->value('scan_admission_sequence') + 1;
        $name = $node.'.txt';
        $revision = UuidV7::generate();
        $id = UuidV7::generate();
        $digest = hash('sha256', $bytes);
        $size = strlen($bytes);
        $tenant = ['tenant_id' => $company];
        $key = $this->app->make(ContentAddressStore::class)->keyFor($company, $digest);
        $blob = new VaultBlob($id, $company, 'tenant:'.$company, $key, $digest, $size, 'vaulter_s3',
            'fixture-object-version', hash('md5', $bytes), UuidV7::generate(), BlobDataKey::encode('fixture-wrapped-dek'));
        $this->admin->table('files.v_drives')->where('id', $drive)->update(['disk' => 'vaulter_s3', 'scan_admission_sequence' => $sequence]);
        if ($previous === null) {
            $this->admin->table('files.v_nodes')->insert($tenant + [
                'id' => $node, 'drive_id' => $drive, 'parent_id' => $root, 'kind' => 'file', 'profile' => 'company',
                'name' => $name, 'name_key' => $name,
            ]);
        }
        $this->admin->table('files.v_blobs')->insert($tenant + [
            'id' => $id, 'scope_key' => $blob->scopeKey, 'storage_key' => $blob->storageKey, 'sha256' => $digest,
            'size_bytes' => $size, 'disk' => $blob->disk, 'storage_version' => $blob->version, 'etag' => $blob->etag,
            'encryption_key_id' => $blob->keyId, 'wrapped_dek' => $blob->wrappedKey, 'status' => 'committed', 'committed_at' => now(),
        ]);
        if ($previous === null) {
            $this->admin->table('files.v_files')->insert($tenant + [
                'id' => $file, 'node_id' => $node, 'mime_type' => 'text/plain', 'size_bytes' => $size, 'revision_count' => 1,
            ]);
        }
        $this->admin->table('files.v_file_revisions')->insert($tenant + [
            'id' => $revision, 'file_id' => $file, 'number' => $number, 'blob_id' => $id, 'sha256' => $digest,
            'size_bytes' => $size, 'mime_type' => 'text/plain', 'original_name' => $name, 'status' => 'committed',
            'scan_status' => 'clean', 'scan_admission_sequence' => $sequence, 'committed_at' => now(),
        ]);
        $this->admin->table('files.v_file_revision_blobs')->insert($tenant + [
            'file_revision_id' => $revision, 'blob_id' => $id, 'role' => 'data', 'ordinal' => 0,
        ]);
        $this->admin->table('files.v_files')->where('id', $file)->update([
            'current_revision_id' => $revision, 'size_bytes' => $size, 'revision_count' => $number,
        ]);
        // Pre-existing clean scan fixture matches the actual configured policy and
        // immutable content identity. No scanner or download guard is substituted.
        $identity = new ImmutableContentIdentity($id, $blob->scopeKey, $blob->disk, $blob->storageKey, $blob->version, $digest, $size);
        $specs = $this->app->make(ScanPolicyResolver::class)->desired((new Drive())->forceFill(['profile' => 'company']));
        $evidence = [];
        foreach ($specs as $spec) {
            if ($spec->mode === ScanMode::Off) {
                continue;
            }
            $policy = $tenant + ['drive_id' => $drive, 'spec_key' => $spec->specKey(), 'scanner_key' => $spec->scannerKey,
                'scanner_version' => $spec->scannerVersion, 'policy_version' => $spec->policyVersion];
            if ($sequence === 1) {
                $this->admin->table('files.v_scan_policy_states')->insert($policy + [
                    'id' => UuidV7::generate(), 'predicate_key' => $spec->predicateKey, 'mode' => $spec->mode->value,
                    'config_fingerprint' => $spec->configFingerprint(), 'rollout_key' => $spec->rolloutKey,
                    'boundary_sequence' => $spec->mode === ScanMode::NewContentOnly ? 0 : null, 'activated_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (!$spec->requiresScan($sequence, $spec->mode === ScanMode::NewContentOnly ? 0 : null) || isset($evidence[$spec->specKey()])) {
                continue;
            }
            $obligation = UuidV7::generate();
            $request = UuidV7::generate();
            $facts = $policy + ['revision_id' => $revision, 'blob_id' => $id, 'scope_key' => $blob->scopeKey,
                'content_identity' => $identity->fingerprint(), 'sha256' => $digest, 'size_bytes' => $size,
                'generation' => 1, 'attempt' => 1, 'outcome' => 'clean'];
            $this->admin->table('files.v_scan_obligations')->insert($facts + [
                'id' => $obligation, 'request_key' => $request, 'state' => 'settled', 'available_at' => now(),
            ]);
            $this->admin->table('files.v_scan_requests')->insert($tenant + [
                'id' => $request, 'obligation_id' => $obligation, 'request_key' => $request,
                'generation' => 1, 'requested_at' => now(), 'reason' => 'fixture', 'correlation_id' => UuidV7::generate(),
            ]);
            $this->admin->table('files.v_scan_evidence')->insert($facts + [
                'id' => UuidV7::generate(), 'obligation_id' => $obligation, 'request_id' => $request, 'observed_at' => now(),
            ]);
            $evidence[$spec->specKey()] = true;
        }
        self::assertNotEmpty($evidence);

        return [$node, $blob, $revision];
    }

    public function testCanonicalFolderRenameAndStarWithCurrentPermission(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root] = $this->drive('Shared', 'company', 'org_company', $this->company);
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'writer']);
            $this->admin->table('access.role_permissions')->insert([
                'account_id' => $this->fixture['binding']['account_id'], 'role_id' => $this->role,
                'company_id' => $this->company, 'module_key' => 'files', 'entity_key' => 'objects', 'action' => 'write',
                'permission_key' => 'files.objects.write', 'effect' => 'allow', 'data_scope' => 'company',
                'field_policy_json' => json_encode(['default_mode' => 'read_write'], JSON_THROW_ON_ERROR),
            ]);
            $show = '/api/vaulter/v1/nodes/'.$root;
            $preview = $this->surface($show, inspect: static function (FilesDrivePrincipal $principal): void {
                self::assertTrue($principal->mayAdvertiseCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
            });
            self::assertSame(200, $preview->getStatusCode(), $preview->getContent());
            self::assertTrue(json_decode($preview->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['abilities']['create']);
            $malformed = $this->surface($show, mode: 'preview-invalid-type');
            self::assertSame(403, $malformed->getStatusCode());
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'reader']);
            $preview = $this->surface($show);
            self::assertSame(200, $preview->getStatusCode());
            self::assertFalse(json_decode($preview->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['abilities']['create']);
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'writer']);
            foreach ([$root, UuidV7::generate()] as $notFile) {
                $download = $this->surface('/api/vaulter/v1/files/'.$notFile.'/download');
                self::assertContains($download->getStatusCode(), [403, 404]);
                self::assertNull($download->headers->get('Location'));
            }
            $path = '/api/vaulter/v1/drives/'.$drive.'/folders';
            $ids = [];
            foreach (['First', 'Second'] as $name) {
                $created = $this->surface($path, 'POST', ['name' => $name, 'parent_id' => $root], '"'.UuidV7::generate().'"');
                self::assertSame(201, $created->getStatusCode(), $created->getContent());
                $node = json_decode($created->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
                $ids[] = $node['id'];
                $rename = $this->surface('/api/vaulter/v1/nodes/'.$node['id'], 'PATCH', ['name' => $name.' renamed'], '"'.UuidV7::generate().'"', etag: $node['etag']);
                self::assertSame(200, $rename->getStatusCode(), $rename->getContent());
                self::assertSame($node['id'], json_decode($rename->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['id']);
                $star = $this->surface('/api/vaulter/v1/nodes/'.$node['id'].'/star', 'PUT');
                self::assertSame(200, $star->getStatusCode(), $star->getContent());
            }
            $first = $this->page($this->surface('/api/vaulter/v1/drives/'.$drive.'/starred?per_page=1'));
            self::assertContains($first['data'][0]['id'], $ids);
            self::assertNotEmpty($first['meta']['next_cursor']);
            $this->switchRole($this->secondRole);
            self::assertSame(422, $this->surface('/api/vaulter/v1/drives/'.$drive.'/starred?per_page=1&cursor='.$first['meta']['next_cursor'], role: $this->secondRole)->getStatusCode());
            self::assertSame(200, $this->surface('/api/vaulter/v1/drives/'.$drive.'/starred', role: $this->secondRole)->getStatusCode());
            $preview = $this->surface($show, role: $this->secondRole, inspect: static function (FilesDrivePrincipal $principal): void {
                self::assertFalse($principal->mayAdvertiseCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
            });
            self::assertSame(200, $preview->getStatusCode());
            self::assertFalse(json_decode($preview->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['abilities']['create']);
            self::assertSame(403, $this->surface($path, 'POST', ['name' => 'Denied'], '"'.UuidV7::generate().'"', role: $this->secondRole)->getStatusCode());
        });
    }

    private function assertTusPartAcknowledgementsAreGuardedAndCannotReopenClosedSession(string $drive, string $root): void
    {
        $runtime = $this->app['db']->connection('pgsql');
        $guard = $this->app->make(StateMachineSqlGuard::class);
        self::assertSame($guard, $this->app->make(StateMachineSqlGuard::class));
        // Only part storage is test-local. The HTTP admissions, session and part
        // repositories, tenant transaction and state guard remain real.
        $storage = new class($runtime) implements TusPartStorage {
            public array $objects = [];
            public int $writes = 0;

            public function __construct(private readonly Connection $runtime) {}

            public function write(TusPart $part, string $bytes): void
            {
                \PHPUnit\Framework\Assert::assertSame(0, $this->runtime->transactionLevel());
                \PHPUnit\Framework\Assert::assertSame($part->sha256, hash('sha256', $bytes));
                \PHPUnit\Framework\Assert::assertSame($part->size, strlen($bytes));
                $key = $part->objectKey();
                if (isset($this->objects[$key])) {
                    \PHPUnit\Framework\Assert::assertSame($this->objects[$key], $bytes);
                }
                $this->objects[$key] = $bytes;
                $this->writes++;
            }

            public function read(TusPart $part): string
            {
                \PHPUnit\Framework\Assert::assertSame(0, $this->runtime->transactionLevel());

                return $this->objects[$part->objectKey()];
            }
        };
        $this->app->instance(TusPartStorage::class, $storage);
        $first = ['part' => 'one'];
        $second = ['part' => 'two'];
        $firstSize = strlen(json_encode((object) $first, JSON_THROW_ON_ERROR));
        $secondSize = strlen(json_encode((object) $second, JSON_THROW_ON_ERROR));
        $length = $firstSize + $secondSize;
        $created = $this->surface('/api/v1/files/uploads/tus', 'POST', [
            'driveId' => $drive, 'parentId' => $root, 'name' => 'two-parts.txt', 'mimeType' => 'text/plain',
        ], extraHeaders: ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_LENGTH' => (string) $length]);
        self::assertSame(201, $created->getStatusCode(), $created->getContent());
        $location = $created->headers->get('Location');
        self::assertMatchesRegularExpression('#^/api/v1/files/uploads/tus/[0-9a-f-]{36}$#', $location);
        $upload = basename($location);
        $session = $this->admin->table('files.v_upload_sessions')->where('tenant_id', $this->company)->where('upload_id', $upload);
        $id = $session->value('id');
        self::assertNotNull($id);
        $parts = $this->admin->table('files.v_upload_parts')->where('upload_session_id', $id)->where('tenant_id', $this->company);
        $patch = fn (int $offset, array $bytes) => $this->surface($location, 'PATCH', $bytes, extraHeaders: [
            'HTTP_CONTENT_TYPE' => 'application/offset+octet-stream',
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => (string) $offset,
        ]);
        $one = $patch(0, $first);
        self::assertSame(204, $one->getStatusCode(), $one->getContent());
        self::assertSame((string) $firstSize, $one->headers->get('Upload-Offset'));
        self::assertSame('uploading', $session->value('status'));
        self::assertSame($firstSize, $session->value('received_bytes'));
        $firstReceived = (clone $parts)->where('part_no', 1)->value('received_at');
        self::assertNotNull($firstReceived);
        $repeat = $patch(0, $first);
        self::assertSame(204, $repeat->getStatusCode());
        self::assertSame((string) $firstSize, $repeat->headers->get('Upload-Offset'));
        self::assertSame(1, (clone $parts)->count());
        self::assertSame($firstReceived, (clone $parts)->where('part_no', 1)->value('received_at'));
        self::assertCount(1, $storage->objects);
        $wrong = $patch($firstSize - 1, $second);
        self::assertSame(409, $wrong->getStatusCode());
        self::assertSame('files.upload_offset_conflict', json_decode($wrong->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
        self::assertNull($wrong->headers->get('Upload-Offset'));
        self::assertSame('1.0.0', $wrong->headers->get('Tus-Resumable'));
        self::assertSame($firstSize, $session->value('received_bytes'));
        self::assertSame(1, (clone $parts)->count());
        $current = $this->surface($location, 'HEAD', extraHeaders: ['HTTP_TUS_RESUMABLE' => '1.0.0']);
        self::assertSame(200, $current->getStatusCode());
        self::assertSame('', $current->getContent());
        self::assertSame((string) $firstSize, $current->headers->get('Upload-Offset'));
        self::assertSame(2, $storage->writes);
        $two = $patch($firstSize, $second);
        self::assertSame(204, $two->getStatusCode(), $two->getContent());
        self::assertSame((string) $length, $two->headers->get('Upload-Offset'));
        self::assertSame($length, $session->value('received_bytes'));
        self::assertSame(2, (clone $parts)->whereNotNull('received_at')->count());
        self::assertCount(2, $storage->objects);
        self::assertSame(3, $storage->writes);
        $head = $this->surface($location, 'HEAD', inspect: function (FilesDrivePrincipal $principal) use ($id, $runtime, $session, $guard, $upload, $length): void {
            self::assertTrue($principal->can(FilesDrivePrincipal::WRITE));
            try {
                $this->app->make(OfficeFilesTransactionContext::class)->run($runtime, $principal->scope,
                    static function (Connection $db) use ($principal, $id): void {
                        $principal->assertCurrent($db);
                        $db->table('files.v_upload_sessions')->where('tenant_id', $principal->scope->scopeId)
                            ->where('id', $id)->update(['status' => 'assembled']);
                    });
                self::fail('Direct upload state mutation bypassed the lifecycle guard.');
            } catch (DirectStateMutationException) {
                self::assertSame(0, $runtime->transactionLevel());
            }
            self::assertSame('uploading', $session->value('status'));
            // Prepare a closed-to-parts session through the actual Vaulter lifecycle,
            // under the same owner scope, model write context and table-specific guard.
            $this->app->make(ReadProjectWriteScopeClient::class)->upload($principal->scope, $upload,
                function (Connection $db) use ($principal, $upload, $length, $guard): void {
                    $principal->assertCurrent($db);
                    [$current] = $this->app->make(VaulterTusSessionReader::class)->authorize($principal->scope, $principal, $upload, lock: true);
                    self::assertSame(UploadStatus::Uploading, $current->status);
                    self::assertSame($length, $current->received_bytes);
                    self::assertSame($length, $current->total_size_bytes);
                    self::assertSame($db, $current->getConnection());
                    $assembled = $this->app->make(VaulterDatabase::class)->write(fn () =>
                        $guard->runGuarded('vaulter.upload.assemble', ['files.v_upload_sessions'],
                            fn () => $this->app->make(UploadSessionManager::class)->markAssembled($current), $db));
                    self::assertSame(UploadStatus::Assembled, $assembled->status);
                    $principal->assertCurrent($db);
                });
        }, extraHeaders: ['HTTP_TUS_RESUMABLE' => '1.0.0']);
        self::assertSame(200, $head->getStatusCode());
        self::assertSame((string) $length, $head->headers->get('Upload-Offset'));
        self::assertSame('assembled', $session->value('status'));
        $closed = $patch(0, $first);
        self::assertSame(422, $closed->getStatusCode());
        self::assertSame('files.upload_chunk_mismatch', json_decode($closed->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
        self::assertNull($closed->headers->get('Upload-Offset'));
        self::assertSame('1.0.0', $closed->headers->get('Tus-Resumable'));
        self::assertSame('assembled', $session->value('status'));
        self::assertSame($length, $session->value('received_bytes'));
        self::assertSame(2, (clone $parts)->count());
        self::assertSame(3, $storage->writes);
        self::assertSame(0, $this->admin->table('files.v_nodes')->where('drive_id', $drive)->where('name', 'two-parts.txt')->count());
    }

    private function assertSignedTrashAndRestore(string $drive, string $root): void
    {
        $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'owner']);
        [$file, $blob, $revision] = $this->seedCleanDownload($this->company, $drive, $root, 'retained bytes');
        $this->admin->table('files.doc_legal_holds')->insert([
            'company_id' => $this->company, 'drive_id' => $drive, 'target_type' => 'file_revision', 'target_id' => $revision,
            'basis_code' => 'audit', 'placed_by_user_id' => $this->actor,
        ]);
        $path = '/api/vaulter/v1/nodes/'.$file;
        $key = static fn () => '"'.UuidV7::generate().'"';
        $node = $this->surface($path);
        self::assertSame(200, $node->getStatusCode(), $node->getContent());
        $item = json_decode($node->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($item['abilities']['manage']);
        $denied = $this->surface($path.'/shares', 'POST', [
            'role' => 'reader', 'scope' => 'item', 'audience' => 'authenticated', 'expires_at' => now()->addHour()->toISOString(),
        ], $key(), inspect: static function (FilesDrivePrincipal $actor): void {
            self::assertTrue($actor->can(FilesDrivePrincipal::PUBLISH));
            self::assertFalse($actor->can(FilesDrivePrincipal::WRITE));
        });
        self::assertSame(403, $denied->getStatusCode(), $denied->getContent());
        self::assertSame(0, $this->admin->table('files.v_node_shares')->where('node_id', $file)->count());

        $trash = $this->surface($path.'/trash', 'POST', key: $key(), inspect: function (FilesDrivePrincipal $actor): void {
            self::assertTrue($actor->can(FilesDrivePrincipal::WRITE));
            $request = $this->app->make('request');
            $resolver = $request->getRouteResolver();
            $route = $this->app['router']->getRoutes()->match($request);
            self::assertSame('vaulter.v1.nodes.trash', $route->getName());
            $request->setRouteResolver(static fn () => $route);
            $scope = $actor->scope;
            $other = new \FlexChassis\Kernel\Scope\ScopeContext(
                gucPrefix: $scope->gucPrefix,
                accountId: $scope->accountId,
                incarnation: $scope->incarnation,
                scopeId: $scope->scopeId,
                scopeMode: $scope->scopeMode,
                visibleScopeIds: $scope->visibleScopeIds,
                actorId: $scope->actorId,
                activeRoleId: $this->secondRole,
                searchPath: $scope->searchPath,
                extensionGucs: $scope->extensionGucs,
                activeRoleSlug: 'employee',
                scopeGucNoun: $scope->scopeGucNoun,
                scopeDescriptor: $scope->scopeDescriptor,
                binding: $scope->binding,
                verifyBinding: $scope->verifyBinding,
                statementTimeoutMs: $scope->statementTimeoutMs,
            );
            try {
                $this->app->make(OfficeFilesTransactionContext::class)->run($this->app['db']->connection('pgsql'), $other, function () use ($request): void {
                    $this->app->make(ScopeVaulterDeletion::class)->handle($request, static fn () => self::fail('Mismatched role reached trash.'));
                });
                self::fail('Mismatched owner frame accepted.');
            } catch (AccessDeniedHttpException) {
                self::assertTrue($actor->can(FilesDrivePrincipal::WRITE));
            } finally {
                $request->setRouteResolver($resolver);
            }
        }, etag: $item['etag']);
        self::assertSame(200, $trash->getStatusCode(), $trash->getContent());
        $listed = $this->page($this->surface('/api/vaulter/v1/drives/'.$drive.'/trash'));
        self::assertSame([$file], array_column($listed['data'], 'id'));
        $blocking = UuidV7::generate();
        $nameKey = $this->admin->table('files.v_nodes')->where('id', $file)->value('name_key');
        $this->admin->table('files.v_nodes')->insert([
            'id' => $blocking, 'tenant_id' => $this->company, 'drive_id' => $drive, 'parent_id' => $root,
            'kind' => 'folder', 'profile' => 'company', 'name' => $item['name'], 'name_key' => $nameKey,
        ]);
        $conflictKey = $key();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $conflict = $this->surface($path.'/restore', 'POST', ['on_conflict' => 'fail'], $conflictKey, etag: $listed['data'][0]['etag']);
            self::assertSame(409, $conflict->getStatusCode(), $conflict->getContent());
            self::assertSame('files.node_name_conflict', json_decode($conflict->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
            self::assertStringNotContainsString($item['name'], $conflict->getContent());
            self::assertStringNotContainsString($root, $conflict->getContent());
            self::assertNotNull($this->admin->table('files.v_nodes')->where('id', $file)->value('trashed_at'));
        }
        $this->admin->table('files.v_nodes')->where('id', $blocking)->update(['name' => 'kept-conflict-folder', 'name_key' => 'kept-conflict-folder']);
        $versionPath = '/api/vaulter/v1/files/'.$file.'/revisions/'.$revision;
        // Unsupported operations never contact the signed-admission server.
        $release = $this->surface($versionPath, 'PATCH', ['keep_forever' => false]);
        self::assertContains($release->getStatusCode(), [403, 404]);
        foreach ([['DELETE', $path], ['DELETE', $versionPath]] as [$method, $url]) {
            self::assertNull(FilesDriveAdmission::capability($method, $url));
            $request = \Illuminate\Http\Request::create($url, $method, server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $this->company, 'HTTP_FLEXCRM_ACTIVE_ROLE' => $this->role,
                'HTTP_IDEMPOTENCY_KEY' => $key(), 'HTTP_IF_MATCH' => $listed['data'][0]['etag'],
            ]);
            $rejected = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($request);
            self::assertContains($rejected->getStatusCode(), [401, 403, 404], $rejected->getContent());
        }
        $restoreKey = $key();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $restored = $this->surface($path.'/restore', 'POST', ['on_conflict' => 'fail'], $restoreKey, etag: $listed['data'][0]['etag']);
            self::assertSame(200, $restored->getStatusCode(), $restored->getContent());
            self::assertSame($file, json_decode($restored->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['id']);
        }
        self::assertSame([], $this->page($this->surface('/api/vaulter/v1/drives/'.$drive.'/trash'))['data']);
        self::assertSame(2, $this->admin->table('files.v_nodes')->where('drive_id', $drive)->where('parent_id', $root)->count());
        self::assertSame($revision, $this->admin->table('files.v_files')->where('node_id', $file)->value('current_revision_id'));
        self::assertSame($blob->id, $this->admin->table('files.v_file_revisions')->where('id', $revision)->value('blob_id'));
        self::assertTrue($this->admin->table('files.doc_legal_holds')->where('target_id', $revision)->whereNull('released_at')->exists());
    }

    public function testRealSignedSeatAndQuotaPermitStagingWithoutPublishingAbortedUpload(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root] = $this->drive('Shared uploads', 'company', 'org_company', $this->company);
            $this->admin->table('files.v_drives')->where('id', $drive)->update(['disk' => 'vaulter_s3']);
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'writer']);
            $this->admin->table('access.role_permissions')->insert([
                'account_id' => $this->fixture['binding']['account_id'], 'role_id' => $this->role,
                'company_id' => $this->company, 'module_key' => 'files', 'entity_key' => 'objects', 'action' => 'write',
                'permission_key' => 'files.objects.write', 'effect' => 'allow', 'data_scope' => 'company',
                'field_policy_json' => json_encode(['default_mode' => 'read_write'], JSON_THROW_ON_ERROR),
            ]);
            $name = 'cancel-before-finish.txt';
            $created = $this->surface('/api/v1/files/uploads/tus', 'POST', [
                'driveId' => $drive, 'parentId' => $root, 'name' => $name, 'mimeType' => 'text/plain',
            ], extraHeaders: ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_LENGTH' => '1024']);
            self::assertSame(201, $created->getStatusCode(), $created->getContent());
            $location = $created->headers->get('Location');
            self::assertMatchesRegularExpression('#^/api/v1/files/uploads/tus/[0-9a-f-]{36}$#', $location);
            self::assertSame('0', $created->headers->get('Upload-Offset'));
            // Client cancellation ends the upload before any binary part or completion request.
            self::assertSame(0, $this->admin->table('files.v_nodes')->where('drive_id', $drive)->where('name', $name)->count());
            $reloaded = $this->surface('/api/v1/files/drive-page?driveId='.$drive);
            self::assertSame(200, $reloaded->getStatusCode(), $reloaded->getContent());
            self::assertSame([], json_decode($reloaded->getContent(), true, flags: JSON_THROW_ON_ERROR)['items']);
            $this->assertTusPartAcknowledgementsAreGuardedAndCannotReopenClosedSession($drive, $root);
            $this->inspectorPermissions(write: true);
            $this->switchRole($this->role);
            $this->assertSignedTrashAndRestore($drive, $root);
        }, uploadAuthorities: true);
    }

}
