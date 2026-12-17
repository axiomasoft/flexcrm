<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use JsonException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class WorkspacePageCursor
{
    private const int TTL_SECONDS = 300;

    public function __construct(
        private Encrypter $cipher,
        private JcsCanonicalizer $jcs,
        private SubjectDirectory $subjects,
    ) {}

    /** A root grant can change without advancing an entity projection's acl_sync_epoch. */
    public function driveContext(Connection $db, FilesDrivePrincipal $actor, int $perPage): string
    {
        $actor->assertCurrent($db);
        $scope = $actor->scope;
        $departments = $this->subjects->departments($scope->scopeId, $scope->actorId, $scope->activeRoleId);
        $acl = $db->scalar(<<<'SQL'
            SELECT encode(sha256(convert_to(COALESCE(string_agg(
                jsonb_build_array(d.id, d.owner_type, d.owner_id, d.profile, d.status, d.root_node_id,
                    d.acl_sync_epoch, n.trashed_at, g.id, g.subject_type, g.subject_id, g.role_key,
                    g.role_version, g.scope, g.expires_at, o.synced_at)::text,
                ',' ORDER BY d.id, g.id), ''), 'UTF8')), 'hex')
              FROM files.v_drives d
              JOIN files.v_nodes n ON n.tenant_id = d.tenant_id AND n.drive_id = d.id AND n.id = d.root_node_id
              JOIN files.v_node_grants g ON g.tenant_id = d.tenant_id AND g.node_id = n.id
                  AND ((g.subject_type = 'org_user' AND g.subject_id = ?)
                      OR (g.subject_type = 'acc_role' AND g.subject_id = ?)
                      OR (g.subject_type = 'org_company' AND g.subject_id = d.tenant_id)
                      OR (g.subject_type = 'org_department' AND g.subject_id = ANY(?::uuid[])))
                  AND (g.expires_at IS NULL OR g.expires_at > statement_timestamp())
              LEFT JOIN files.ref_org_departments o ON o.company_id = d.tenant_id AND o.id = d.owner_id
             WHERE d.tenant_id = ?
            SQL, [$scope->actorId, $scope->activeRoleId, '{'.implode(',', $departments ?? []).'}', $scope->scopeId], false);

        return hash('sha256', $this->jcs->canonicalizeValue([
            'operation' => 'GET /api/v1/drives', 'sort' => 'id:asc', 'per_page' => $perPage,
            'identity' => (new FilesScope($scope))->grantIdentity(), 'mode' => $scope->scopeMode->value,
            'visible' => $scope->visibleScopeIds, 'versions' => $actor->versions, 'departments' => $departments, 'acl' => $acl,
        ], zeroFloat: true));
    }

    public function seal(?string $cursor, string $context): ?string
    {
        if ($cursor === null) {
            return null;
        }
        $token = $this->cipher->encrypt($this->jcs->canonicalizeValue([
            'context' => $context, 'cursor' => $cursor, 'expires' => time() + self::TTL_SECONDS,
        ], zeroFloat: true), false);

        return rtrim(strtr($token, '+/', '-_'), '=');
    }

    public function open(?string $token, string $context): ?string
    {
        if ($token === null) {
            return null;
        }
        $encoded = strtr($token, '-_', '+/');
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || rtrim(base64_encode($bytes), '=') !== $encoded) {
            throw new UnprocessableEntityHttpException();
        }
        try {
            $payload = $this->cipher->decrypt($encoded, false);
            $data = json_decode($payload, true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new UnprocessableEntityHttpException();
        }
        if (!is_array($data) || ($data['context'] ?? null) !== $context
            || !is_int($data['expires'] ?? null) || $data['expires'] <= time()
            || !is_string($data['cursor'] ?? null) || $data['cursor'] === '') {
            throw new UnprocessableEntityHttpException();
        }

        return $data['cursor'];
    }
}
