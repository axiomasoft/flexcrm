<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Closure;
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
    private const string MOVE = 'vaulter.v1.nodes.move';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private AccessResolver $access,
        private LegalHoldRepository $holds,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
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
