<?php

declare(strict_types=1);

namespace App\Operations;

use BackedEnum;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7 as Identifiers;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AdmittedClaimsExtractor;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use LogicException;
use Opis\JsonSchema\Validator;
use ReflectionClass;
use ReflectionNamedType;

/** Request-scoped CRM bindings for the admitted SDK operation. */
final class CrmOperationHost
{
    private OperationResource $resource;

    private PreparedAuthorization $grant;
    private array $claims;

    public function __construct(private readonly Application $app) {}

    public function spec(string $id): CompiledOperationSpec
    {
        OperationServiceProvider::resourceClass($id);
        return $this->app->make($id);
    }

    public function admit(): void
    {
        $this->claims = $this->app->make(AdmittedClaimsExtractor::class)->extract(FlexCrmAccessContext::class.'.delegation');
    }

    public function hooks(): PipelineHooks
    {
        return new PipelineHooks(
            schemaValidatorFn: static function (array $input, array $schema): void {
                $validator = new Validator();
                $schemaObject = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
                if (!$validator->validate((object) $input, $schemaObject)->isValid()) {
                    throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid operation input.');
                }
            },
            scopeResolverFn: function (OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext {
                $this->resource = $this->app->make(OperationServiceProvider::resourceClass($spec->operationId));
                // SDK operations can declare their boundary DTOs alongside the handler.
                if (!class_exists($spec->handlerClass)) {
                    throw new LogicException('The compiled operation handler is unavailable.');
                }
                $this->admit();
                $db = $this->app->make(ScopedDatabasePort::class);
                $scope = $db->run($db->scope(...));
                if ($scope->accountId !== $this->claims['account_id'] || $scope->actorId !== $this->claims['actor_id']
                    || $scope->scopeId !== $this->claims['company_id'] || $scope->activeRoleId !== $this->claims['active_role_id']) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'access.scope_changed', 'The admitted scope changed.');
                }

                return $scope;
            },
            tariffGateFn: function (ScopeContext $scope, CompiledOperationSpec $spec): void {
                $requirement = $this->entitlement($spec);
                $gate = $this->app->make(TariffGatePort::class);
                $decision = $gate->requireFeature($scope->accountId, $requirement['appSlot'], true, $this->claims['policy_epoch']);
                if (!$decision->allowed) {
                    throw new DomainProblem(ProblemCategory::EntitlementRequired, 'entitlements.feature_disabled', 'An active entitlement is required for this mutation.');
                }
                if ($decision->stale || $decision->policyEpoch < $this->claims['policy_epoch']) {
                    throw new DomainProblem(ProblemCategory::Unavailable, 'entitlements.snapshot_stale', 'A current entitlement is required for this mutation.');
                }
            },
            permissionGateFn: function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {
                $this->grant = $this->resource->prepare($spec, $scope, $input);
                if ($this->grant->actorId !== $scope->actorId || $this->grant->companyId !== $scope->scopeId
                    || $this->grant->activeRoleId !== $scope->activeRoleId || $this->grant->principalId !== $this->claims['principal_id']) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'access.scope_changed', 'The authorized scope changed.');
                }
            },
            // AccessPipeline::prepare enforces writes recursively before returning its grant.
            flsWriteGuardFn: function (): void {
                if (!$this->grant->mutation) {
                    throw new LogicException('A mutation authorization is required.');
                }
            },
            confirmationGateFn: static fn () => throw new LogicException('Human confirmation is required for this operation.'),
            rateLimiterFn: function (): void {
                $response = $this->app->make(ThrottleRequests::class)->handle($this->app->make('request'), static fn () => new Response(), 'api-write');
                if ($response->getStatusCode() >= 400) {
                    throw new DomainProblem(ProblemCategory::RateLimited, 'access.rate_limit_exceeded', 'Operation rate limit exceeded.');
                }
            },
            epochFenceVerifierFn: function (ConnectionInterface $db): void {
                $this->app->make(EpochFenceRevalidator::class)->revalidate($this->grant, $db);
                $this->resource->revalidate($db, $this->grant);
            },
            idempotencyFenceFn: fn (ConnectionInterface $db, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): ?OperationResultEnvelope =>
                $this->app->make(OperationReceiptStore::class)->fence($db, $spec->operationId, $key, $digest, $this->grant->principalId),
            idempotencyStoreFn: fn (ConnectionInterface $db, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, OperationResultEnvelope $result) =>
                $this->app->make(OperationReceiptStore::class)->store($db, $spec->operationId, $key, $digest, $this->grant->principalId, $result),
            inputHydratorFn: self::hydrateInput(...),
            handlerResolverFn: fn (string $handler): object => $this->app->make($handler),
            flsReadProjectorFn: fn (ScopeContext $scope, CompiledOperationSpec $spec, array $payload): array => $this->resource->project($this->grant, $payload),
            dirtySetSignalerFn: fn (ScopeContext $scope): bool => $this->app->make(DirtySetSignalInterface::class)->signal($scope->accountId, (int) (microtime(true) * 1000)),
            contextFactoryFn: fn (ScopeContext $scope, OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): OperationContext => new OperationContext(
                UuidV7::fromString($this->grant->accountId), UuidV7::fromString($this->grant->companyId), $scope->scopeMode->value, $scope->visibleScopeIds,
                UuidV7::fromString($this->grant->actorId), UuidV7::fromString($this->grant->activeRoleId), null, [$this->entitlement($spec)['appSlot']],
                $this->grant->policyEpoch, UuidV7::fromString(Identifiers::generate()), $envelope->idempotencyKey,
                $envelope->headers['traceparent'], $envelope->deadlineMonotonicNs, $envelope->channel->value,
            ),
        );
    }

    /** @param class-string $inputClass */
    private static function hydrateInput(string $inputClass, array $input): object
    {
        $parameters = (new ReflectionClass($inputClass))->getConstructor()?->getParameters() ?? [];
        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();
            if (!isset($input[$name]) || !$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $class = $type->getName();
            if (is_subclass_of($class, BackedEnum::class)) {
                // The compiled input schema validated the backing scalar before entering Tx1.
                $input[$name] = $class::from($input[$name]);
            }
        }

        return new $inputClass(...$input);
    }

    private function entitlement(CompiledOperationSpec $spec): array
    {
        $requirement = $spec->entitlements[0] ?? [];
        if (count($spec->entitlements) !== 1 || !is_string($requirement['appSlot']) || !is_string($requirement['featureKey'])
            || $requirement['quotaKey'] !== null || $requirement['requiresUserSeat']) {
            throw new LogicException('Unsupported operation entitlement declarations.');
        }
        return $requirement;
    }
}
