<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\Repositories\PgSavedViewRepository;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\Exceptions\SavedViews\SavedViewException;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;
use Packman\Panels\SavedViews\Data\SavedQuery;
use Packman\Panels\SavedViews\Data\SavedViewRef;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewScope;
use Packman\Panels\SavedViews\Internal\ViewConfigValidator;
use stdClass;

final readonly class FlexCrmSavedViewAdapter implements SavedViewRepository
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipelinePort $authority,
        private PgSavedViewRepository $views,
        private ViewSchemaProvider $schemas,
        private ViewConfigValidator $validator,
    ) {}

    public function viewsFor(ViewContext $context, ViewScope $scope): array
    {
        $scope = $this->mapScope($scope, $this->admit($context));

        return $this->database->run(fn (): array => $this->views->list($this->database->connection(), $scope));
    }

    public function save(ViewContext $context, SaveViewInput $input): SavedViewRef
    {
        $scope = $this->mapScope($input->scope, $this->admit($context));
        if ($input->id !== null) {
            $this->assertId($input->id);
        }
        $schema = $this->schemas->schema($context, $scope->entityHandle);
        $config = JsonDocuments::map($input->config);
        $this->validate($config, $schema);
        $json = json_encode($config, JSON_THROW_ON_ERROR);
        if ($input->kind === '' || strlen($input->kind) > 64 || $input->localizedName === [] || strlen($json) > 65536) {
            throw SavedViewException::invalid();
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $values = [
            'kind' => $input->kind, 'name' => json_encode($input->localizedName, JSON_THROW_ON_ERROR),
            'config' => $json, 'schema_version' => $schema->version,
            'created_by' => $context->actorId, 'created_at' => $now->format('Y-m-d H:i:s.uP'), 'updated_at' => $now->format('Y-m-d H:i:s.uP'),
        ];

        return $this->mutate($scope, fn (Connection $db): SavedViewRef =>
            $this->views->save($db, $scope, $input->id, $input->expectedRevision, $values));
    }

    public function delete(ViewContext $context, string $viewId): void
    {
        $row = $this->find($context, $viewId);
        if ($row === null) {
            return;
        }
        $scope = $this->views::scope($row);
        if ($scope->ownerId !== null) {
            $this->schemas->schema($context, $scope->entityHandle);
        }
        $this->mutate($scope, fn (Connection $db) => $this->views->delete($db, $scope, $viewId));
    }

    public function setDefault(ViewContext $context, string $viewId): SavedViewRef
    {
        $row = $this->find($context, $viewId) ?? throw SavedViewException::notFound();
        $scope = $this->views::scope($row);
        if ($scope->ownerId !== null) {
            $this->schemas->schema($context, $scope->entityHandle);
        }

        return $this->mutate($scope, fn (Connection $db): SavedViewRef => $this->views->setDefault($db, $scope, $viewId));
    }

    public function compile(ViewContext $context, string $viewId): SavedQuery
    {
        $row = $this->find($context, $viewId) ?? throw SavedViewException::notFound();
        $schema = $this->schemas->schema($context, $row->entity_code);
        if ($schema->version !== $row->schema_version) {
            throw SavedViewException::invalid();
        }
        $config = $this->validate(json_decode($row->config, true, flags: JSON_THROW_ON_ERROR), $schema);

        return new SavedQuery($schema->version, JsonDocuments::capture($config['filters']), $config['sorts'],
            $config['columns'], $config['groupBy']);
    }

    private function admit(ViewContext $context): ScopeContext
    {
        if ($this->database->isActive()) {
            throw SavedViewException::denied();
        }
        $scope = $this->database->run(fn (): ScopeContext => $this->database->scope());
        if ($context->actorKind !== 'user' || $scope->actorId !== $context->actorId || $scope->scopeId === null
            || $scope->scopeMode->isSystem() || $scope->accountId !== $context->tenant->id()) {
            throw SavedViewException::denied();
        }

        return $scope;
    }

    private function mapScope(ViewScope $scope, ScopeContext $context): ViewScope
    {
        if (strlen($scope->entityHandle) > 128 || ($scope->workspaceId !== null && $scope->workspaceId !== $context->scopeId)
            || ($scope->ownerId !== null && ($scope->ownerId !== $context->actorId || $scope->ownerKind !== 'user'))) {
            throw SavedViewException::denied();
        }

        return new ViewScope($scope->entityHandle, $context->scopeId, $scope->ownerKind, $scope->ownerId);
    }

    private function find(ViewContext $context, string $id): ?stdClass
    {
        $this->assertId($id);
        $this->admit($context);

        return $this->database->run(fn (): ?stdClass => $this->views->find($this->database->connection(), $id));
    }

    /**
     * @template T
     * @param Closure(Connection): T $write
     * @return T
     */
    private function mutate(ViewScope $scope, Closure $write): mixed
    {
        if ($this->database->isActive()) {
            throw SavedViewException::denied();
        }
        if ($scope->ownerId !== null) {
            return $this->database->run(fn (): mixed => $write($this->database->connection()));
        }

        $grant = $this->authority->prepare('core.view.manage_shared', [], input: []);
        SixStageAccessPipeline::assertOutsideTransaction($grant->connection);
        if ($grant->companyId !== $scope->workspaceId) {
            throw SavedViewException::denied();
        }

        return $this->authority->execute($grant, function (Connection $db) use ($write): mixed {
            $this->views->allowSharedMutation($db);

            return $write($db);
        });
    }

    private function validate(array $config, \Packman\Panels\SavedViews\Data\ViewSchema $schema): array
    {
        try {
            return $this->validator->validate($config, $schema);
        } catch (InvalidArgumentException) {
            throw AntiOracleQueryAstGuard::invalid();
        }
    }

    private function assertId(string $id): void
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
            throw SavedViewException::notFound();
        }
    }
}
