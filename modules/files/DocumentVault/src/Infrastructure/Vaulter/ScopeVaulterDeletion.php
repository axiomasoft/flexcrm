<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Enums\Access\Ability;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Node;

final readonly class ScopeVaulterDeletion
{
    public const array PROFILES = ['company', 'department', 'personal', ProjectDriveProfile::PROFILE, 'vertical-object'];
    private const string MOVE = 'vaulter.v1.nodes.move';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private AccessResolver $access,
        private LegalHoldRepository $holds,
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private ReadProjectWriteScopeClient $projects,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('vaulter.v1.files.revisions.update', 'vaulter.v1.documents.revisions.update')) {
            return $this->refuseRelease($request);
        }
        if (!$request->routeIs(self::MOVE, 'vaulter.v1.drives.destroy', 'vaulter.v1.nodes.trash',
            'vaulter.v1.nodes.purge', 'vaulter.v1.files.revisions.destroy')) {
            return $next($request);
        }
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $company = $scope->scopeId ?? throw new LogicException('Vault deletion requires an active company.');

        // Signed trash already runs under FilesAclBindings' verified project write frame.
        // Re-entering the tenant runtime while it holds the drive lock is forbidden.
        if ($actor instanceof FilesDrivePrincipal && $request->routeIs('vaulter.v1.nodes.trash')) {
            if ($scope !== $actor->scope || !$request->isMethod('POST') || !$actor->can(FilesDrivePrincipal::WRITE)
                || $request->getPathInfo() !== '/api/vaulter/v1/nodes/'.$request->route('node').'/trash') {
                throw new AccessDeniedHttpException();
            }
            $db = $this->database->connection('pgsql');
            $actor->assertCurrent($db);
            $pdo = $db->getRawPdo();
            $response = $next($request);
            if ($pdo !== $db->getRawPdo()) {
                throw new AccessDeniedHttpException();
            }
            $actor->assertCurrent($db);

            return $response;
        }

        return $this->transaction->run($this->database->connection('pgsql'), $scope, function () use ($request, $company, $actor, $next): Response {
            if ($request->routeIs(self::MOVE)) {
                $this->assertCrossDriveMoveAllowed($request, $actor, $company);
            }

            return $next($request);
        });
    }

    /** A signed attempt to release is checked under the same T → N → F/D → R locks as retain. */
    private function refuseRelease(Request $request): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $node = $request->route('node');
        $revision = $request->route('revision');
        $kind = $request->routeIs('vaulter.v1.files.revisions.update') ? 'file' : 'document';
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || $actor->seatPoolEpoch === null
            || !$actor->can(FilesDrivePrincipal::WRITE) || !$request->isMethod('PATCH')
            || !is_string($node) || !ReadDrivePageInput::uuid($node)
            || !is_string($revision) || !ReadDrivePageInput::uuid($revision)
            || $request->getPathInfo() !== '/api/vaulter/v1/'.$kind.'s/'.$node.'/revisions/'.$revision
            || $request->json()->all() !== ['keep_forever' => false]) {
            throw new AccessDeniedHttpException();
        }
        $inspector = $this->inspector;
        $drive = $this->pages->driveOf($actor, $node);

        return $this->projects->room($scope, $drive, $node,
            static function (Connection $db) use ($request, $scope, $actor, $inspector, $drive, $node, $revision, $kind): never {
                $actor->assertCurrent($db);
                if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock_shared(pg_catalog.hashtextextended(?, 0))',
                    ['vaulter:drives:'.$drive], false)) {
                    throw new HttpException(409);
                }
                $profile = $db->table('files.v_nodes')->where('tenant_id', $scope->scopeId)->where('drive_id', $drive)
                    ->where('id', $node)->whereNull('trashed_at')->where('kind', $kind)->lock('for update nowait')->value('profile');
                if (!in_array($profile, self::PROFILES, true)) {
                    throw new NotFoundHttpException();
                }
                [$item] = $inspector->visible($db, $actor, $drive, [$node], $request);
                if (($item['abilities']['edit'] ?? false) !== true) {
                    throw new AccessDeniedHttpException();
                }
                $owner = $db->table('files.v_'.$kind.'s')->where('tenant_id', $scope->scopeId)
                    ->where('node_id', $node)->lock('for update nowait')->value('id') ?? throw new NotFoundHttpException();
                $pinned = $db->table('files.v_'.$kind.'_revisions')->where('tenant_id', $scope->scopeId)
                    ->where($kind.'_id', $owner)->where('id', $revision)->lock('for update nowait')->value('keep_forever')
                    ?? throw new NotFoundHttpException();
                $actor->assertCurrent($db);
                // No public command can prove the absence of all consumers.
                throw new HttpException($pinned ? 423 : 403);
            });
    }

    private function assertCrossDriveMoveAllowed(Request $request, Authorizable $actor, string $company): void
    {
        $sourceId = $request->route('node');
        $parentId = $request->input('destination_id');
        if (!is_string($sourceId) || !Str::isUuid($sourceId) || !is_string($parentId) || !Str::isUuid($parentId)) {
            return;
        }

        $nodes = Node::query()->where('tenant_id', $company)->whereNull('trashed_at')->whereKey([$sourceId, $parentId])->get()->keyBy('id');
        $source = $nodes->get(strtolower($sourceId));
        $parent = $nodes->get(strtolower($parentId));
        if ($source instanceof Node && $parent instanceof Node && $source->drive_id !== $parent->drive_id
            && $this->access->can($actor, Ability::Move, $source) && $this->access->can($actor, Ability::Create, $parent)
            && $this->holds->blocksDeletion($company, (string) $source->drive_id, [(string) $source->id])) {
            throw NodeDeletionBlockedException::forOperation('node.move', 'legal_hold_active');
        }
    }
}
