<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Crypt;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\FileRevisionReadRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Repositories\FileStoreRepository;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;

/** Local encrypted storage. The operation UUID identifies the node, its only revision and its blob. */
final readonly class LocalFiles
{
    public function __construct(private PostgresConnection $db, private string $storage) {}

    public function decode(string $data): string
    {
        $bytes = base64_decode($data, true);
        abort_if($bytes === false || $bytes === '' || strlen($bytes) > 5 * 1024 * 1024, 422);

        return $bytes;
    }

    public static function reserve(CompanyDrive $tree, Node $parent, array $input, string $bytes): array
    {
        $id = $input['operation'];
        $scope = ['tenant_id' => $tree->drive->tenant_id, 'id' => $id];
        $key = $tree->drive->tenant_id.'-'.$id;
        $hash = hash('sha256', $bytes);
        $size = strlen($bytes);
        $intent = compact('id', 'key', 'hash', 'size');
        $existing = Blob::query()->where($scope)->first();
        if ($existing) {
            $matches = $tree->visible()->whereKey($id)->where('kind', NodeKind::File)
                ->where('parent_id', $parent->id)->where('created_by', $tree->user)->where('name', $input['name'])->exists();
            abort_unless($matches && $existing->disk === CompanyDrive::DISK && $existing->storage_key === $key
                && $existing->sha256 === $hash && in_array($existing->status, [BlobStatus::Pending, BlobStatus::Committed], true), 409);

            return $intent + ['committed' => $existing->status === BlobStatus::Committed];
        }

        $tree->insert($id, $parent->id, $input['name'], $parent->properties['project'] ?? null, $size);
        app(VaulterDatabase::class)->write(function () use ($tree, $scope, $key, $hash, $size, $id, $input) {
            $content = $scope + ['sha256' => $hash, 'size_bytes' => $size];
            Blob::query()->insert($content + ['storage_key' => $key, 'disk' => CompanyDrive::DISK, 'scope_key' => $key]);
            app(FileStoreRepository::class)->create($scope + [
                'node_id' => $id, 'size_bytes' => $size, 'created_by' => $tree->user,
            ]);
            app(FileRevisionStoreRepository::class)->create($content + [
                'file_id' => $id, 'number' => 1, 'blob_id' => $id,
                'original_name' => $input['name'], 'created_by' => $tree->user,
            ]);
        });

        return $intent + ['committed' => false];
    }

    public function publish(CompanyDrive $tree, array $intent, string $bytes): array
    {
        $id = $intent['id'];
        if (! $intent['committed']) {
            $this->store($intent['key'], $bytes);
            $this->db->transaction(fn () => app(VaulterDatabase::class)->write(fn () => $this->commit($tree, $intent)));
        }

        return ['id' => $id];
    }

    private function store(string $key, string $bytes): void
    {
        $temp = tempnam($this->storage, 'upload-');
        abort_if($temp === false, 503);
        try {
            $encrypted = Crypt::encryptString($bytes);
            abort_unless(file_put_contents($temp, $encrypted) === strlen($encrypted) && rename($temp, $this->storage.'/'.$key), 503);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    private function commit(CompanyDrive $tree, array $intent): void
    {
        $id = $intent['id'];
        $tenant = $tree->drive->tenant_id;
        $node = $tree->visible()->whereKey($id)->where('kind', NodeKind::File)->lockForUpdate()->first() ?? abort(404);
        $blob = Blob::query()->where('tenant_id', $tenant)->where('disk', CompanyDrive::DISK)
            ->where('storage_key', $intent['key'])->where('sha256', $intent['hash'])->lockForUpdate()->find($id) ?? abort(409);
        if ($blob->status === BlobStatus::Committed) {
            return;
        }
        abort_unless($blob->status === BlobStatus::Pending, 409);
        $file = $node->file()->where('tenant_id', $tenant)->find($id) ?? abort(409);
        $revision = $file->versions()->where('tenant_id', $tenant)->where('blob_id', $id)
            ->where('status', 'pending')->lockForUpdate()->find($id) ?? abort(409);
        app(StateMachineSqlGuard::class)->runGuarded('vaulter.local.publish', [$blob->getTable(), $revision->getTable()],
            static function () use ($blob, $revision) {
                $blob->forceFill(['status' => BlobStatus::Committed, 'committed_at' => now(), 'ref_count' => 1])->save();
                $revision->forceFill(['status' => 'committed', 'committed_at' => now()])->save();
            }, $this->db);
        app(FileStoreRepository::class)->repointHead($file, $id, null, $intent['size'], 1);
        app(DriveStoreRepository::class)->reserveBytes($tree->drive, $intent['size']);
    }

    public static function locate(CompanyDrive $tree, string $id): array
    {
        $node = $tree->find($id, NodeKind::File);
        $revision = app(FileRevisionReadRepository::class)->head($node) ?? abort(404);
        abort_unless($revision->id === $id && $revision->file_id === $id && $revision->blob_id === $id
            && $revision->tenant_id === $tree->drive->tenant_id && $revision->status === 'committed'
            && ! $revision->quarantined_at && in_array($revision->scan_status, ['clean', 'not_required'], true), 404);
        $blob = $revision->blob()->where('tenant_id', $tree->drive->tenant_id)->where('disk', CompanyDrive::DISK)
            ->whereNull('quarantined_at')->where('status', BlobStatus::Committed)->first() ?? abort(404);
        abort_unless($blob->storage_key === $tree->drive->tenant_id.'-'.$id && $blob->isIntact(), 409);

        return ['name' => $node->name, 'key' => $blob->storage_key, 'hash' => $blob->sha256];
    }

    public function download(array $file): array
    {
        $bytes = Crypt::decryptString(file_get_contents($this->storage.'/'.$file['key']));
        abort_unless(hash_equals($file['hash'], hash('sha256', $bytes)), 409);

        return ['name' => $file['name'], 'data' => base64_encode($bytes)];
    }
}
