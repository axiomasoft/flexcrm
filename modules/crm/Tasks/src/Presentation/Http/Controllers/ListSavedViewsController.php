<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Packman\Context\Data\ScopeRef;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewScope;

final readonly class ListSavedViewsController
{
    public function __construct(
        private ScopedDatabasePort $database,
        private ViewSchemaProvider $schemas,
        private SavedViewRepository $views,
    ) {}

    public function __invoke(ListSavedViewsRequest $request): AnonymousResourceCollection
    {
        $scope = $this->database->run(fn (): ScopeContext => $this->database->scope());
        if ($scope->actorId === null || $scope->scopeId === null || $scope->scopeMode->isSystem()) {
            throw new WireError('authorization_denied', 403, 'Saved views require an admitted workspace and user.');
        }

        $entity = $request->validated('entity_handle');
        $shared = in_array($request->validated('shared'), ['1', 'true'], true);
        $context = new ViewContext(new ScopeRef($scope->accountId), 'user', $scope->actorId);
        $this->schemas->schema($context, $entity);
        $viewScope = new ViewScope($entity, $scope->scopeId, $shared ? null : 'user', $shared ? null : $scope->actorId);

        return SavedViewResource::collection($this->views->viewsFor($context, $viewScope));
    }
}
