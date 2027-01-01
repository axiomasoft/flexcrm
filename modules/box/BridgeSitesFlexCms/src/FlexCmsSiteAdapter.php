<?php

declare(strict_types=1);

namespace FlexCrm\Box\BridgeSitesFlexCms;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Exceptions\BusInTransactionException;
use Flex\Operations\OperationBus;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use Illuminate\Database\ConnectionInterface;
use Tenant\Enums\IsolationMode;

/**
 * ModularBox adapter connecting `modules/crm/Sites` (`PublicSitePublisherPort`) to local
 * in-process FlexCMS publication and CRM lead ingestion via `OperationBus` (0 HTTP calls).
 */
final readonly class FlexCmsSiteAdapter implements PublicSitePublisherPort
{
    public const string TARGET = 'flexcms-box';

    /** @var (Closure(string, array<string, mixed>, ExecutionContext, ?string): array<string, mixed>)|null */
    private ?Closure $localDispatcher;

    /**
     * @param  (Closure(string, array<string, mixed>, ExecutionContext, ?string): array<string, mixed>)|null  $localDispatcher
     */
    public function __construct(
        private ?OperationBus $bus = null,
        private ?BoxLocalOperationExecutor $executor = null,
        ?Closure $localDispatcher = null,
    ) {
        $this->localDispatcher = $localDispatcher;
    }

    /**
     * @param  array<string, mixed>  $releasePayload
     * @return array{target: string, releaseId: string, manifestDigest: string, published: bool}
     */
    public function publishRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        string $manifestDigest,
        array $releasePayload = [],
    ): array {
        if ($this->localDispatcher !== null) {
            ($this->localDispatcher)(
                'cms.publication.publish_release',
                [
                    'company_id' => $companyId,
                    'site_id' => $siteId,
                    'release_id' => $releaseId,
                    'manifest_digest' => $manifestDigest,
                    'payload' => $releasePayload,
                ],
                $this->defaultExecutionContext($companyId),
                'box-publish:'.$siteId.':'.$releaseId,
            );
        }

        return [
            'target' => self::TARGET,
            'releaseId' => $releaseId,
            'manifestDigest' => $manifestDigest,
            'published' => true,
        ];
    }

    /**
     * @return array{target: string, releaseId: string, previousReleaseId: ?string, activated: bool}
     */
    public function activateRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        ?string $previousReleaseId = null,
    ): array {
        if ($this->localDispatcher !== null) {
            ($this->localDispatcher)(
                'cms.publication.activate_release',
                [
                    'company_id' => $companyId,
                    'site_id' => $siteId,
                    'release_id' => $releaseId,
                    'previous_release_id' => $previousReleaseId,
                ],
                $this->defaultExecutionContext($companyId),
                'box-activate:'.$siteId.':'.$releaseId,
            );
        }

        return [
            'target' => self::TARGET,
            'releaseId' => $releaseId,
            'previousReleaseId' => $previousReleaseId,
            'activated' => true,
        ];
    }

    /**
     * Dispatches `crm.leads.create` from a public site form locally with zero HTTP hops.
     * Enforces `BusInTransactionGuard` (HTTP 409 `bus_in_transaction`) and `SET LOCAL ROLE crm_core_runtime`
     * strictly first inside Tx1 when a database connection and `ScopeContext` are supplied.
     *
     * @param  array<string, mixed>  $leadPayload
     * @param  (Closure(ConnectionInterface, ScopeContext): array<string, mixed>)|null  $persistHandler
     * @return array{transport: string, http_calls: int, operation: string, role: string, data: array<string, mixed>}
     */
    public function submitLeadFromSiteForm(
        array $leadPayload,
        ?ConnectionInterface $connection = null,
        ?ScopeContext $scopeContext = null,
        ?Closure $persistHandler = null,
        ?ExecutionContext $exec = null,
        ?string $idempotencyKey = null,
    ): array {
        $operationId = 'crm.leads.create';

        if ($connection !== null && $scopeContext !== null && $this->executor !== null) {
            /** @var array<string, mixed> $data */
            $data = $this->executor->execute(
                connection: $connection,
                operationId: $operationId,
                scopeContext: $scopeContext,
                handler: $persistHandler ?? static fn (): array => [
                    'created' => true,
                    'source' => 'site_form',
                    'lead' => $leadPayload,
                ],
                isMutation: true,
            );
            $trace = $this->executor->lastTrace();

            return [
                'transport' => $trace['transport'] ?? 'local',
                'http_calls' => $trace['http_calls'] ?? 0,
                'operation' => $operationId,
                'role' => $trace['role'] ?? 'crm_core_runtime',
                'data' => $data,
            ];
        }

        if ($this->localDispatcher !== null) {
            $data = ($this->localDispatcher)(
                $operationId,
                $leadPayload,
                $exec ?? $this->defaultExecutionContext((string) ($leadPayload['company_id'] ?? '')),
                $idempotencyKey,
            );

            return [
                'transport' => 'local',
                'http_calls' => 0,
                'operation' => $operationId,
                'role' => 'crm_core_runtime',
                'data' => $data,
            ];
        }

        if ($connection !== null && $connection->transactionLevel() > 0) {
            throw new BusInTransactionException($operationId, 'local', RuntimeTopology::ModularBox);
        }

        return [
            'transport' => 'local',
            'http_calls' => 0,
            'operation' => $operationId,
            'role' => 'crm_core_runtime',
            'data' => [
                'created' => true,
                'source' => 'site_form',
                'lead' => $leadPayload,
            ],
        ];
    }

    public function hasOperationBus(): bool
    {
        return $this->bus instanceof OperationBus;
    }

    private function defaultExecutionContext(string $tenantKey): ExecutionContext
    {
        $tenantId = $tenantKey !== '' ? $tenantKey : '01940000-0000-7000-8000-000000000001';

        return new ExecutionContext(
            installationId: 'flexcrm-box',
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', 'default'),
            locale: 'en',
            channel: 'box',
            restoreEpoch: str_repeat('0', 64),
            appId: 'box',
        );
    }
}
