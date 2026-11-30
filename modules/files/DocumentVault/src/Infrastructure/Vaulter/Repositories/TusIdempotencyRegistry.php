<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use UnexpectedValueException;

final class TusIdempotencyRegistry
{
    public function lock(Connection $db, ScopeContext $scope, string $key): void
    {
        $locked = $db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$this->digest($scope, $key)], false);
        if ($locked !== true) {
            throw new UploadRefusal('upload_completion_in_progress', 409, retryable: true);
        }
    }

    /** @return array{node_id:string, revision_id:string}|null */
    public function find(Connection $db, ScopeContext $scope, string $upload, string $key): ?array
    {
        $row = $this->query($db, $scope, $key)->first();
        if ($row === null) {
            return null;
        }
        if ($row->scope_id !== $upload) {
            throw new UploadRefusal('idempotency_key_conflict', 409);
        }
        if ($row->status !== 'completed' || $row->receipt_body === null || new \DateTimeImmutable($row->expires_at) <= new \DateTimeImmutable()) {
            throw new UploadRefusal('idempotency_key_expired', 422);
        }
        $receipt = json_decode($row->receipt_body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_string($receipt['node_id'] ?? null) || !is_string($receipt['revision_id'] ?? null)) {
            throw new UnexpectedValueException('Invalid Vault upload receipt.');
        }

        return $receipt;
    }

    /** @param array{node_id:string, revision_id:string} $receipt */
    public function store(Connection $db, ScopeContext $scope, string $upload, string $key, array $receipt): void
    {
        $created = now();
        $digest = $this->digest($scope, $key);
        $db->table('files.v_idempotency_keys')->insert([
            'id' => (string) Str::uuid7(),
            'scope_digest' => $digest,
            'tenant_kind' => 'tenant',
            'tenant_id' => $scope->scopeId,
            'scope_kind' => 'upload',
            'scope_id' => $upload,
            'actor_kind' => 'user',
            'actor_id' => $scope->actorId,
            'operation' => 'files.tus.complete',
            'idempotency_key' => base64_encode($key),
            'request_hash' => hash('sha256', $upload),
            'status' => 'completed',
            'receipt_kind' => 'files.tus.complete',
            'codec_version' => 1,
            'receipt_body' => json_encode($receipt, JSON_THROW_ON_ERROR),
            'http_code' => 200,
            'created_at' => $created,
            'completed_at' => $created,
            'expires_at' => $created->copy()->addHours(24),
        ]);
    }

    private function query(Connection $db, ScopeContext $scope, string $key): Builder
    {
        return $db->table('files.v_idempotency_keys')->where('tenant_id', $scope->scopeId)
            ->where('actor_id', $scope->actorId)->where('operation', 'files.tus.complete')->where('scope_digest', $this->digest($scope, $key));
    }

    private function digest(ScopeContext $scope, string $key): string
    {
        return hash('sha256', json_encode(['files.tus.complete', $scope->scopeId, $scope->actorId, $scope->activeRoleId, base64_encode($key)], JSON_THROW_ON_ERROR));
    }
}
