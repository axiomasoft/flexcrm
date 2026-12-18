<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class InitialFilesDirectoryConsumer implements ConsumerHandlerInterface
{
    public const string NAME = 'files.initial_directory';
    public const string EVENT = 'org.files_directory.initialized.v1';

    public function __construct(
        private Application $app,
        private DatabaseManager $database,
        private OrgProjectionRepository $projections,
        private FencedConsumer $consumer = new FencedConsumer(),
    ) {}

    public function consumerName(): string { return self::NAME; }

    public function run(): int
    {
        $db = $this->database->connection('pgsql');
        $binding = $this->verifyBinding($db);
        $result = $this->consumer->consumeBatch($db, $this, 'files-initial-'.$binding->accountId, 20);
        return $result->ackedCount;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $db = $this->database->connection('pgsql');
        $binding = $this->verifyBinding($db);
        $event = $delivery->envelope;
        $p = $event->payload;
        $keys = ['company_id','user_id','role_id','role_slug','assignment_id','role_revision','incarnation','recovery_generation'];
        foreach (['company_id','user_id','role_id','assignment_id'] as $field) {
            if (!is_string($p[$field] ?? null) || !UuidV7::isValid($p[$field])) {
                throw new LogicException('Initial Files directory delivery identity is invalid.');
            }
        }
        if ($event->eventType !== self::EVENT || $event->producerCell !== 'crm' || $event->routingScope !== 'intra_account'
            || $event->actorType !== 'system' || $event->accountId !== $binding->accountId || $event->originScopeType !== 'company'
            || $event->scopeId === null || $event->originScopeId !== $event->scopeId || $event->schemaVersion !== 1
            || count($p) !== count($keys) || array_diff($keys, array_keys($p)) || $p['company_id'] !== $event->scopeId
            || $p['incarnation'] !== $binding->incarnation || $p['recovery_generation'] !== $binding->recoveryGeneration
            || $event->orderingKey !== 'files-directory:'.$p['assignment_id'] || $event->orderingSeq !== 1
            || !is_int($p['role_revision']) || $p['role_revision'] < 1 || $p['role_revision'] !== $event->revision
            || !is_string($p['role_slug']) || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $p['role_slug']) !== 1
            || !hash_equals($event->payloadSha256, (new OutboxWriter())->canonicalizePayload($p)['digest'])) {
            throw new LogicException('Initial Files directory delivery provenance is invalid.');
        }
        $scope = new ScopeContext('flexcrm', $binding->accountId, $binding->incarnation, $event->scopeId, ScopeMode::Scoped,
            [$event->scopeId], $p['user_id'], $p['role_id'], SchemaSearchPath::from(['files','ext']),
            activeRoleSlug: $p['role_slug'], scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resourceRef, $binding->incarnation, $binding->recoveryGeneration,
            ));
        $this->projections->apply($scope, $event);
    }

    private function verifyBinding(ConnectionInterface $db): CellTenantBinding
    {
        if ($db->transactionLevel() !== 0 || $db->getConfig('username') !== 'office_files_worker') {
            throw new LogicException('Initial directory consumption requires the Files worker.');
        }
        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'office_files_worker', restricted: true);
        $binding = FilesHttpTenantResolver::deployedBinding($this->app);
        $marker = $db->selectOne("SELECT resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'", [], false);
        if ($binding === null || $marker === null || $binding->resourceRef !== 'account:'.$binding->accountId
            || $binding->resourceRef !== $marker->resource_ref || $binding->incarnation !== $marker->incarnation
            || $binding->recoveryGeneration !== $marker->recovery_generation) {
            throw new LogicException('Initial directory consumption has an invalid tenant binding.');
        }
        return $binding;
    }
}
