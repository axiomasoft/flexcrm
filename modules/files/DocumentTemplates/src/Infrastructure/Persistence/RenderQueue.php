<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\DocumentTemplates\Application\Render\Actions\RunDocumentRenderAction;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Str;
use LogicException;

final readonly class RenderQueue
{
    public const string TYPE = 'files.templates.render';
    public const int TIMEOUT = 215;
    public const int LEASE = 225;

    public function __construct(private QueueRegistry $registry, private Factory $queues, private Repository $config) {}

    public function seal(ScopeContext $scope, string $job): string
    {
        $scope = OfficeFilesTransactionContext::forCompany($scope);
        $binding = $scope->binding ?? throw new LogicException('A verified Files binding is required.');

        return $this->registry->seal(self::TYPE, [
            'job' => $job, 'account' => $scope->accountId, 'company' => $scope->scopeId, 'actor' => $scope->actorId,
            'role' => $scope->activeRoleId, 'slug' => $scope->activeRoleSlug, 'incarnation' => $scope->incarnation,
            'resource' => $binding->resourceRef, 'generation' => $binding->recoveryGeneration,
            'protocol' => $binding->protocol, 'owner' => $binding->ownerId,
        ]);
    }

    public function push(Connection $db, string $envelope): void
    {
        $queue = $this->queues->connection('database');
        $names = array_values(array_filter($this->config->get('runtime.queue_names', []), static fn (mixed $name): bool =>
            is_string($name) && str_ends_with($name, ':doc-render')));
        if (!$queue instanceof DatabaseQueue || $queue->getDatabase() !== $db || $db->transactionLevel() < 1
            || count($names) !== 1 || (int) $this->config->get('queue.connections.database.retry_after') <= self::LEASE) {
            throw DocumentTemplatesProblems::fromCode('render_queue_unavailable', 503);
        }
        $id = $queue->pushRaw(json_encode([
            'uuid' => (string) Str::uuid7(),
            'displayName' => self::TYPE,
            'job' => QueueContextBoundary::JOB,
            'timeout' => self::TIMEOUT,
            'backoff' => self::LEASE,
            'data' => ['envelope' => $envelope],
        ], JSON_THROW_ON_ERROR), $names[0]);
        if ($id === null || $id === false) {
            throw DocumentTemplatesProblems::fromCode('render_queue_unavailable', 503);
        }
    }

    /** @param array<string,bool|int|string|null> $payload */
    public static function handle(RunDocumentRenderAction $run, array $payload): void
    {
        $incarnation = self::required($payload['incarnation'] ?? null);
        $company = RenderRequestDto::uuid($payload['company'] ?? null);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: RenderRequestDto::uuid($payload['account'] ?? null), incarnation: $incarnation,
            scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
            actorId: RenderRequestDto::uuid($payload['actor'] ?? null), activeRoleId: RenderRequestDto::uuid($payload['role'] ?? null),
            searchPath: SchemaSearchPath::from(['files', 'ext']), activeRoleSlug: $payload['slug'] ?? null, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                self::required($payload['resource'] ?? null), $incarnation,
                isset($payload['generation']) ? self::required($payload['generation']) : null,
                self::required($payload['protocol'] ?? null), self::required($payload['owner'] ?? null),
            ),
        );
        $run->execute($scope, RenderRequestDto::uuid($payload['job'] ?? null));
    }

    private static function required(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new LogicException('Invalid signed renderer scope.');
        }

        return $value;
    }
}
