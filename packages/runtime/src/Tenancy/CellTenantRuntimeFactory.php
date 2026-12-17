<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use InvalidArgumentException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Runtime\SafeTenantRuntime;

/**
 * Product-neutral factory assembling a real SafeTenantRuntime and ContextRequestBoundary
 * bound to a cell process's verified tenant binding.
 */
final class CellTenantRuntimeFactory
{
    public const string BINDING_CAPABILITY = 'tenant:binding-verification';

    /**
     * @param Closure(): ?CellTenantBinding $bindingResolver
     * @param (Closure(Selection, Purpose, CellTenantBinding): ResourceDescriptor)|null $databaseResolver
     */
    public static function buildRuntime(
        Closure $bindingResolver,
        ?Closure $databaseResolver = null,
        ?ParticipantDeclaration $databaseParticipant = null,
    ): SafeTenantRuntime {
        if (($databaseResolver === null) !== ($databaseParticipant === null)) {
            throw new InvalidArgumentException('A database resolver and participant must be supplied together.');
        }
        $profiles = [
            CellTenantBinding::DEFAULT_PROFILE => [
                'version' => 1,
                'modes' => ['tenant'],
                'requiredCapabilities' => [self::BINDING_CAPABILITY],
                'bindingCapability' => self::BINDING_CAPABILITY,
            ],
        ];

        $verifier = new class($bindingResolver) implements BindingVerifier {
            /** @param Closure(): ?CellTenantBinding $bindingResolver */
            public function __construct(private readonly Closure $bindingResolver) {}

            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                $deployed = ($this->bindingResolver)();
                if ($deployed === null || !$input->access instanceof CellTenantBindingFacet) {
                    throw new BindingMismatch();
                }
                $actual = $input->access->binding;
                if ($actual->accountId !== $deployed->accountId
                    || $actual->resourceRef !== $input->expected->resourceRef
                    || $actual->incarnation !== $input->expected->incarnation
                    || $actual->recoveryGeneration !== $input->expected->routeRevision
                    || $deployed->resourceRef !== $input->expected->resourceRef
                    || $deployed->incarnation !== $input->expected->incarnation
                    || $deployed->recoveryGeneration !== $input->expected->routeRevision) {
                    throw new BindingMismatch();
                }

                return new VerifiedBinding($input->expected, 'cell-process-binding', $deployed->recoveryGeneration);
            }
        };

        $resolver = new class($bindingResolver, $databaseResolver) implements ContextResolver {
            public function __construct(private readonly Closure $bindingResolver, private readonly ?Closure $databaseResolver) {}

            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                $identity = $selection->identity;
                $expected = $selection->expectedBinding;
                if ($selection->mode !== IsolationMode::Tenant || $expected === null
                    || $identity === null || $identity->namespace !== 'account') {
                    throw new ContextDenied();
                }

                $deployed = ($this->bindingResolver)();
                if ($deployed === null) {
                    throw new ContextUnavailable();
                }

                if ($identity->id !== $deployed->accountId) {
                    throw new ContextDenied();
                }
                if ($expected->resourceRef !== $deployed->resourceRef || $expected->incarnation !== $deployed->incarnation) {
                    throw new StaleIncarnation();
                }
                if ($expected->routeRevision !== $deployed->recoveryGeneration) {
                    throw new StaleRoute();
                }

                $isolation = new IsolationContext(
                    $selection->mode,
                    $identity,
                    $selection->expectedProfile,
                    $expected,
                    $selection->extensions,
                );

                $facets = [CellTenantRuntimeFactory::BINDING_CAPABILITY => new CellTenantBindingFacet($deployed)];
                if ($this->databaseResolver !== null) {
                    $database = ($this->databaseResolver)($selection, $purpose, $deployed);
                    if (!$database instanceof ResourceDescriptor) {
                        throw new ContextDenied();
                    }
                    $facets['tenant:database'] = $database;
                }

                return new ResolvedIsolation(ContextState::active($isolation), new FacetBindings($facets));
            }
        };

        $builder = new CompositionBuilder($profiles, [[
            'id' => 'cell:binding-verifier',
            'slot' => 'tenant:binding/default',
            'spiVersion' => 1,
            'service' => $verifier,
            'capabilities' => [self::BINDING_CAPABILITY],
        ]]);

        if ($databaseParticipant !== null) {
            $builder->register($databaseParticipant);
        }

        return new SafeTenantRuntime($resolver, $builder->compile());
    }

    /**
     * @param Closure(Request): mixed $select
     */
    public static function buildBoundary(TenantRuntime $runtime, Container $app, Closure $select): ContextRequestBoundary
    {
        return new ContextRequestBoundary(
            $runtime,
            $app,
            static function (Request $request) use ($select): Selection {
                $selection = $select($request);
                if (!TenantSelectionMode::isTenant($selection)) {
                    throw new ScopeRequired();
                }

                return $selection;
            },
        );
    }
}
