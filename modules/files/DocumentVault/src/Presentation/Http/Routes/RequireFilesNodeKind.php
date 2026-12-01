<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use Closure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Repositories\NodeReadRepository;

final readonly class RequireFilesNodeKind
{
    public function __construct(private NodeReadRepository $nodes, private AccessResolver $access) {}

    public function handle(Request $request, Closure $next, string $kind): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $id = $request->route('node');
        $node = is_string($id) ? $this->nodes->find($id) : null;
        if ($node === null || $node->tenant_id !== $scope->scopeId || $node->trashed_at !== null
            || $node->kind->value !== $kind || !$this->access->can($actor, Ability::View, $node)) {
            throw new NotFoundHttpException();
        }

        return $next($request);
    }
}
