<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Content\ScanPolicyResolver;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;

final readonly class CreateFilesDriveController
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private RoleRegistry $roles,
        private VaulterDatabase $vaulter,
        private ScanPolicyResolver $scanPolicies,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if (!$actor instanceof FilesDrivePrincipal
            || $actor->scope !== $scope
            || !$actor->can(FilesDrivePrincipal::WRITE)
            || $actor->seatPoolEpoch === null) {
            throw new AccessDeniedHttpException();
        }
        $key = $request->header('Idempotency-Key');
        if (!is_string($key) || preg_match('/\A[A-Za-z0-9._:\-]{1,200}\z/D', $key) !== 1) {
            throw new UnprocessableEntityHttpException('Valid Idempotency-Key header is required.');
        }
        if ((string) $request->server->get('QUERY_STRING') !== '' || $request->query() !== []) {
            throw new UnprocessableEntityHttpException('Query parameters are not allowed.');
        }
        $raw = $request->getContent();
        if ($raw === '' || !$request->isJson()) {
            throw new UnprocessableEntityHttpException('JSON body is required.');
        }
        $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($body) || array_diff(array_keys($body), ['name', 'profile'])) {
            throw new UnprocessableEntityHttpException('Only name and optional profile are allowed.');
        }
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '' || mb_strlen($name) > 180 || preg_match('~[\x00-\x1f/\\\\]~u', $name) === 1) {
            throw new UnprocessableEntityHttpException('Drive name must be 1..180 printable characters.');
        }
        $profile = $body['profile'] ?? 'company';
        if (!in_array($profile, ['company', 'personal'], true)) {
            throw new UnprocessableEntityHttpException('Profile must be company or personal.');
        }
        $requestHash = hash('sha256', json_encode(['name' => $name, 'profile' => $profile], JSON_THROW_ON_ERROR));

        [$data, $status] = $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            function (Connection $db) use ($actor, $scope, $key, $requestHash, $name, $profile): array {
                $actor->assertCurrent($db);
                $company = $scope->scopeId;
                $user = $scope->actorId;
                $scopeDigest = hash('sha256', json_encode(['files.drive.create', $company, $user, $key], JSON_THROW_ON_ERROR));
                if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$scopeDigest], false) !== true) {
                    throw new ConflictHttpException('Drive creation is already in progress.');
                }
                $existingKey = $db->table('files.v_idempotency_keys')
                    ->where('tenant_id', $company)->where('scope_digest', $scopeDigest)->first();
                if ($existingKey !== null) {
                    if (!hash_equals(trim((string) $existingKey->request_hash), $requestHash)) {
                        throw new ConflictHttpException('Idempotency-Key was already used with different parameters.');
                    }
                    $receipt = json_decode((string) $existingKey->receipt_body, true, flags: JSON_THROW_ON_ERROR);
                    $actor->assertCurrent($db);

                    return [$receipt, 200];
                }
                if (!$db->table('files.ref_org_companies')->where('company_id', $company)->where('id', $company)->exists()) {
                    throw new AccessDeniedHttpException();
                }
                if ($profile === 'personal') {
                    if (!$db->table('files.ref_org_users')->where('company_id', $company)->where('id', $user)->where('is_active', true)->exists()) {
                        throw new AccessDeniedHttpException();
                    }
                    $ownerType = 'org_user';
                    $ownerId = $user;
                    $existingPersonal = $db->table('files.v_drives')
                        ->where('tenant_id', $company)->where('owner_type', $ownerType)
                        ->where('owner_id', $ownerId)->where('profile', 'personal')->first();
                    if ($existingPersonal !== null) {
                        $payload = [
                            'id' => $existingPersonal->id,
                            'name' => $existingPersonal->name,
                            'profile' => $existingPersonal->profile,
                            'status' => $existingPersonal->status,
                            'root_node_id' => $existingPersonal->root_node_id,
                        ];
                        $this->storeIdempotency($db, $company, $user, $scopeDigest, $key, $requestHash, $payload);
                        $actor->assertCurrent($db);

                        return [$payload, 200];
                    }
                    $driveId = UuidV7::generate();
                } else {
                    $ownerType = 'org_company';
                    $hasDefault = $db->table('files.v_drives')
                        ->where('tenant_id', $company)->where('owner_type', $ownerType)
                        ->where('owner_id', $company)->where('profile', 'company')->exists();
                    $driveId = UuidV7::generate();
                    $ownerId = $hasDefault ? $driveId : $company;
                }

                $rootId = UuidV7::generate();
                $now = now();
                $db->table('files.v_drives')->insert([
                    'id' => $driveId,
                    'tenant_id' => $company,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'profile' => $profile,
                    'name' => $name,
                    'disk' => 'vaulter_s3',
                    'root_node_id' => $rootId,
                    'status' => 'active',
                    'created_by' => $user,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $db->table('files.v_nodes')->insert([
                    'id' => $rootId,
                    'tenant_id' => $company,
                    'drive_id' => $driveId,
                    'profile' => $profile,
                    'kind' => 'folder',
                    'name' => $name,
                    'name_key' => mb_strtolower($name),
                    'created_by' => $user,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $db->table('files.v_node_grants')->insert([
                    'id' => UuidV7::generate(),
                    'tenant_id' => $company,
                    'node_id' => $rootId,
                    'subject_type' => 'org_user',
                    'subject_id' => $user,
                    'role_key' => 'owner',
                    'role_version' => $this->roles->latest('owner')->version,
                    'scope' => 'subtree',
                    'granted_by' => $user,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $storage = Drive::on('pgsql')->useWritePdo()->where('tenant_id', $company)->findOrFail($driveId);
                $this->vaulter->write(function () use ($storage): void {
                    $this->scanPolicies->initialize($storage, DriveContext::system($storage, 'drive creation'));
                });
                $payload = [
                    'id' => $driveId,
                    'name' => $name,
                    'profile' => $profile,
                    'status' => 'active',
                    'root_node_id' => $rootId,
                ];
                $this->storeIdempotency($db, $company, $user, $scopeDigest, $key, $requestHash, $payload);
                $actor->assertCurrent($db);

                return [$payload, 201];
            },
        );

        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }

    /** @param array<string, mixed> $payload */
    private function storeIdempotency(
        Connection $db,
        string $company,
        string $user,
        string $scopeDigest,
        string $key,
        string $requestHash,
        array $payload,
    ): void {
        $now = now();
        $db->table('files.v_idempotency_keys')->insert([
            'id' => UuidV7::generate(),
            'scope_digest' => $scopeDigest,
            'tenant_kind' => 'company',
            'tenant_id' => $company,
            'scope_kind' => 'company',
            'scope_id' => $company,
            'actor_kind' => 'org_user',
            'actor_id' => $user,
            'operation' => 'files.drive.create',
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
            'status' => 'completed',
            'receipt_kind' => 'drive',
            'codec_version' => 1,
            'receipt_body' => json_encode($payload, JSON_THROW_ON_ERROR),
            'http_code' => 201,
            'resource_kind' => 'drive',
            'resource_id' => $payload['id'],
            'created_at' => $now,
            'completed_at' => $now,
            'expires_at' => now()->addDay(),
        ]);
    }
}
