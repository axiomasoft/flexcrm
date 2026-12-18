<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ConfirmDriveMoveInput;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\WorkspacePageCursor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\MoveOptions;

final readonly class DriveMoveConfirmationRepository
{
    private const string OPERATION = 'files.nodes.move_confirmed';

    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private ReadProjectWriteScopeClient $projects,
        private WorkspacePageCursor $tokens,
        private JcsCanonicalizer $jcs,
        private RoleRegistry $roles,
        private SubjectDirectory $subjects,
        private AccessResolver $access,
    ) {}

    public function preview(FilesDrivePrincipal $actor, ConfirmDriveMoveInput $input, Request $request): array
    {
        return $this->transition($actor, $input, $request, null);
    }

    public function confirm(FilesDrivePrincipal $actor, ConfirmDriveMoveInput $input, Request $request, string $key): array
    {
        return $this->transition($actor, $input, $request, $key);
    }

    private function transition(FilesDrivePrincipal $actor, ConfirmDriveMoveInput $input, Request $request, ?string $key): array
    {
        $drive = $this->pages->driveOf($actor, $input->node);
        try {
            // Projects admission happens before the transaction that takes the drive lock.
            return $this->projects->room($actor->scope, $drive, $input->node, function (Connection $db) use ($actor, $input, $request, $drive, $key): array {
                $actor->assertCurrent($db);
                $result = $this->locked($db, $actor, $input, $request, $drive, $key);
                $actor->assertCurrent($db);

                return $result;
            });
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw new ConflictHttpException();
            }
            throw $error;
        }
    }

    private function locked(Connection $db, FilesDrivePrincipal $actor, ConfirmDriveMoveInput $input, Request $request, string $drive, ?string $key): array
    {
        if ($input->node === $input->targetId) {
            throw new ConflictHttpException();
        }
        // VaulterDatabase::lockAggregate('drives', ...) serializes tree changes.
        // Lock each ancestor too: grant, revoke and inheritance writers lock the node itself.
        $this->fence($db, 'vaulter:drives:'.$drive);
        $scope = $actor->scope;
        $ids = [$input->node, $input->targetId];
        $chains = $this->chains($db, $scope->scopeId, $drive, $ids);
        [$source, $target] = $this->inspector->visible($db, $actor, $drive, $ids, $request);
        $handle = $this->inspector->handle($db, $actor, $drive);
        $storage = $handle->model();
        if (!$source['abilities']['move'] || !$target['abilities']['create'] || !$this->access->canCreateIn($actor, $storage)) {
            throw new AccessDeniedHttpException();
        }
        if ($source['parent_id'] === null || $target['kind'] !== 'folder' || isset($chains[$input->targetId][$input->node])) {
            throw new ConflictHttpException();
        }
        $identity = (new FilesScope($scope))->grantIdentity();
        if ($key !== null) {
            $digest = $this->hash([self::OPERATION, $identity, $key]);
            $fingerprint = $this->hash((array) $input);
            $this->fence($db, $digest);
            $receipt = $db->table('files.v_idempotency_keys')->where('tenant_id', $scope->scopeId)
                ->where('actor_id', $scope->actorId)->where('operation', self::OPERATION)->where('scope_digest', $digest)
                ->lock('for share nowait')->first();
            if ($receipt !== null) {
                if ($receipt->request_hash !== $fingerprint || $receipt->status !== 'completed'
                    || $source['parent_id'] !== $input->targetId || new \DateTimeImmutable($receipt->expires_at) <= new \DateTimeImmutable()) {
                    throw DocumentVaultProblems::fromCode('idempotency_conflict', 409);
                }

                // Reproject for the current reader. Never replay a cached ACL or a stale file name.
                return $source;
            }
        }
        if ($source['etag'] !== $input->sourceEtag || $target['etag'] !== $input->targetEtag) {
            throw new PreconditionFailedHttpException();
        }
        if ($source['parent_id'] === $input->targetId) {
            throw new ConflictHttpException();
        }
        $collision = $db->table('files.v_nodes')->where('tenant_id', $scope->scopeId)->where('drive_id', $drive)
            ->where('parent_id', $input->targetId)->whereNull('trashed_at')
            ->where('name_key', $chains[$input->node][$input->node]['name_key'])->exists();
        [$changes, $acl] = $this->audience($db, $scope->scopeId, $input, $chains);
        $departments = $this->subjects->departments($scope->scopeId, $scope->actorId, $scope->activeRoleId)
            ?? throw new AccessDeniedHttpException();
        sort($departments, SORT_STRING);
        $context = $this->hash([
            self::OPERATION, $identity, $actor->versions, $actor->seatPoolEpoch, $departments,
            $drive, $storage->root_node_id, $storage->profile, $storage->owner_type, $storage->owner_id,
            $storage->version, $storage->acl_sync_epoch, $input->node, $source['parent_id'], $input->targetId,
            $input->sourceEtag, $input->targetEtag, $chains, $acl,
        ]);
        if ($key === null) {
            return [
                'conflicts' => $collision ? ['name'] : [], 'aclChanges' => $changes,
                'sourceEtag' => $source['etag'], 'targetEtag' => $target['etag'],
                'confirmation' => $collision ? null : $this->tokens->seal(self::OPERATION, $context),
            ];
        }
        try {
            if ($collision || $this->tokens->open($input->confirmation, $context) !== self::OPERATION) {
                throw new ConflictHttpException();
            }
        } catch (UnprocessableEntityHttpException) {
            throw new ConflictHttpException();
        }

        // The PHP API takes the two sequences of the exact authorized representations matched above.
        $moved = $handle->nodes()->move($input->node, $input->targetId, new MoveOptions(
            expectedSequence: $source['sequence'], expectedDestinationSequence: $target['sequence'],
        ));
        if ($moved->id !== $input->node || $moved->parentId !== $input->targetId) {
            throw new ConflictHttpException();
        }
        [$node] = $this->inspector->visible($db, $actor, $drive, [$input->node], $request);
        $created = now();
        $db->table('files.v_idempotency_keys')->insert([
            'id' => UuidV7::generate(), 'scope_digest' => $digest, 'tenant_kind' => 'tenant', 'tenant_id' => $scope->scopeId,
            'scope_kind' => 'node', 'scope_id' => $input->node, 'actor_kind' => 'user', 'actor_id' => $scope->actorId,
            'operation' => self::OPERATION, 'idempotency_key' => base64_encode($key), 'request_hash' => $fingerprint,
            'status' => 'completed', 'receipt_kind' => self::OPERATION, 'codec_version' => 1, 'receipt_body' => '{}',
            'http_code' => 200, 'created_at' => $created, 'completed_at' => $created, 'expires_at' => $created->copy()->addHours(24),
        ]);

        return $node;
    }

    private function fence(Connection $db, string $key): void
    {
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false) !== true) {
            throw new ConflictHttpException();
        }
    }

    /** Reject a stale closure instead of certifying only a prefix of either path. */
    private function chains(Connection $db, string $company, string $drive, array $ids): array
    {
        $rows = $db->table('files.v_node_ancestors as a')
            ->join('files.v_nodes as n', static fn ($join) => $join->on('n.tenant_id', 'a.tenant_id')
                ->on('n.drive_id', 'a.drive_id')->on('n.id', 'a.ancestor_id'))
            ->where('a.tenant_id', $company)->where('a.drive_id', $drive)->whereIn('a.descendant_id', $ids)
            ->whereNull('n.trashed_at')->orderBy('n.id')->orderBy('a.descendant_id')->lock('for update of n nowait')
            ->get(['a.descendant_id', 'a.depth', 'a.crosses_boundary', 'n.id', 'n.parent_id', 'n.inherit_grants', 'n.access_version', 'n.name_key']);
        $chains = [];
        foreach ($rows as $row) {
            $chains[$row->descendant_id][$row->id] = (array) $row;
        }
        $root = $db->table('files.v_drives')->where('tenant_id', $company)->where('id', $drive)->value('root_node_id');
        foreach ($ids as $id) {
            if (!isset($chains[$id][$id])) {
                throw new NotFoundHttpException();
            }
            $cursor = $id;
            $blocked = false;
            for ($depth = 0; $depth < count($chains[$id]); ++$depth) {
                $row = $chains[$id][$cursor] ?? null;
                if ($row === null || $row['depth'] !== $depth || $row['crosses_boundary'] !== $blocked) {
                    throw new ConflictHttpException();
                }
                $blocked = $blocked || !$row['inherit_grants'];
                $cursor = $row['parent_id'];
            }
            if ($cursor !== null || $row['id'] !== $root) {
                throw new ConflictHttpException();
            }
        }

        return $chains;
    }

    /** Compare effective role unions per subject. Only aggregate counts leave the transaction. */
    private function audience(Connection $db, string $company, ConfirmDriveMoveInput $input, array $chains): array
    {
        $from = $chains[$input->node];
        $into = $chains[$input->targetId];
        $inherits = $from[$input->node]['inherit_grants'];
        $ids = array_keys($from + $into);
        $grants = $db->table('files.v_node_grants')->where('tenant_id', $company)->whereIn('node_id', $ids)
            ->whereRaw('(expires_at IS NULL OR expires_at > statement_timestamp())')->orderBy('id')->lock('for share nowait')
            ->get(['id', 'node_id', 'subject_type', 'subject_id', 'role_key', 'role_version', 'scope', 'expires_at']);
        $shares = $db->table('files.v_node_shares')->where('tenant_id', $company)->whereIn('node_id', $ids)
            ->whereNull('revoked_at')->whereRaw('(expires_at IS NULL OR expires_at > statement_timestamp())')
            ->whereRaw('(max_uses IS NULL OR use_count < max_uses)')->orderBy('id')->lock('for share nowait')
            ->get(['id', 'node_id', 'audience', 'role_key', 'role_version', 'scope', 'expires_at', 'version']);
        $before = $after = $acl = [];
        $direct = $lost = $gained = 0;
        foreach ([$grants, $shares] as $set) {
            foreach ($set as $grant) {
                $node = $grant->node_id;
                $local = $node === $input->node;
                $subtree = $grant->scope === 'subtree';
                $old = $local || ($subtree && isset($from[$node]) && !$from[$node]['crosses_boundary']);
                $new = $local || ($inherits && $subtree && isset($into[$node]) && !$into[$node]['crosses_boundary']);
                $bits = $this->roles->get($grant->role_key, $grant->role_version)->bits;
                $subject = isset($grant->audience) ? 'share:'.$grant->id : $grant->subject_type.':'.$grant->subject_id;
                $acl[] = [(array) $grant, $bits, $old, $new];
                if ($old) {
                    $before[$subject] = ($before[$subject] ?? 0) | $bits;
                }
                if ($new) {
                    $after[$subject] = ($after[$subject] ?? 0) | $bits;
                }
                $direct += (int) $local;
                $lost += (int) ($old && !$new);
                $gained += (int) ($new && !$old);
            }
        }
        $expanded = array_filter($after, static fn ($bits, $id) => ($bits & ~($before[$id] ?? 0)) !== 0, ARRAY_FILTER_USE_BOTH);

        return [[
            'inherits' => $inherits, 'directRetained' => $direct, 'inheritedLost' => $lost,
            'inheritedGained' => $gained, 'expandedSubjects' => count($expanded),
        ], $acl];
    }

    private function hash(array $value): string
    {
        return hash('sha256', $this->jcs->canonicalizeValue($value, zeroFloat: true));
    }
}
