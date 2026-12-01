<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Str;
use LogicException;

final readonly class DocxQueue
{
    public const string TYPE = 'files.vaulter.docx_exchange';
    public const int TIMEOUT = 170;
    public const int LEASE = 175;

    public function __construct(private QueueRegistry $registry, private Factory $queues, private Repository $config) {}

    public function prepare(ScopeContext $scope, string $job): string
    {
        $scope = OfficeFilesTransactionContext::forCompany($scope);
        $binding = $scope->binding ?? throw new LogicException('A verified Files binding is required.');

        return $this->registry->seal(self::TYPE, [
            'job' => $job,
            'company' => $scope->scopeId,
            'account' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'resource' => $binding->resourceRef,
            'generation' => $binding->recoveryGeneration,
            'protocol' => $binding->protocol,
            'owner' => $binding->ownerId,
        ]);
    }

    public function push(Connection $db, string $envelope): void
    {
        $queue = $this->queues->connection('database');
        $name = $this->config->get('queue.connections.database.queue');
        if (!$queue instanceof DatabaseQueue || $queue->getDatabase() !== $db || $db->transactionLevel() < 1
            || !is_string($name) || !in_array($name, $this->config->get('runtime.queue_names', []), true)
            || (int) $this->config->get('queue.connections.database.retry_after') <= self::LEASE) {
            throw new LogicException('DOCX jobs require the Files transactional worker queue.');
        }

        $id = $queue->pushRaw(json_encode([
            'uuid' => (string) Str::uuid7(),
            'displayName' => self::TYPE,
            'job' => QueueContextBoundary::JOB,
            'timeout' => self::TIMEOUT,
            'backoff' => self::LEASE,
            'data' => ['envelope' => $envelope],
        ], JSON_THROW_ON_ERROR), $name);
        if ($id === null || $id === false) {
            throw new LogicException('The DOCX worker job was not enqueued.');
        }
    }

    /** @param array<string, bool|int|string|null> $payload */
    public static function scope(array $payload): ScopeContext
    {
        $incarnation = self::required($payload['incarnation'] ?? null);
        $company = self::required($payload['company'] ?? null);
        $generation = $payload['generation'] ?? null;

        return OfficeFilesTransactionContext::forCompany(new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::required($payload['account'] ?? null),
            incarnation: $incarnation,
            scopeId: $company,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$company],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                self::required($payload['resource'] ?? null), $incarnation,
                $generation === null ? null : self::required($generation),
                self::required($payload['protocol'] ?? null),
                self::required($payload['owner'] ?? null),
            ),
        ));
    }

    private static function required(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new LogicException('Invalid signed DOCX job scope.');
        }

        return $value;
    }
}
