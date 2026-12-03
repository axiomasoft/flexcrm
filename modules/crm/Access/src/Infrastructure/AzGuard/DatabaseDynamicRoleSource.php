<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Attributes\AsSource;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use DateTimeImmutable;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use Illuminate\Contracts\Container\Container;
use Throwable;

#[AsSource('dynamic_roles')]
final readonly class DatabaseDynamicRoleSource implements DynamicRoleSource, ProvidesRoleGrants, ProvidesPermissions, DescribesSchema
{
    public function __construct(
        private Container $app,
        private ?TenantRoleAndGrantSource $delegate = null,
    ) {}

    public function id(): string { return 'dynamic_roles'; }

    public function volatility(): Volatility { return Volatility::Volatile; }

    public function isDynamic(): bool { return true; }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        return new SourceDescription(
            $this->id(),
            self::class,
            [
                DynamicRoleSource::class,
                ProvidesGrants::class,
                ProvidesRoleGrants::class,
                FiltersQueries::class,
                ProvidesPermissions::class,
                DescribesSchema::class,
            ],
            true,
            'Active role permission matrix, ltree/resource assignments, and entity shares',
            volatility: $this->volatility(),
        );
    }

    public function catalogRevision(EvaluationContext $context): int|string
    {
        $delegate = $this->resolveDelegate();
        if ($delegate !== null) {
            $revision = $delegate->catalogRevision($context);
            if ($revision !== '0:0:0000000000000000') {
                return $revision;
            }
        }

        $host = $this->activeHostContext();
        if ($host !== null) {
            try {
                $claims = $host->claims();
                $snapshot = $host->snapshot();

                return sprintf(
                    '%d:%d:%s',
                    (int) ($snapshot['policy_epoch'] ?? 1),
                    (int) ($snapshot['role_revision'] ?? 1),
                    (string) ($claims['active_role_id'] ?? ''),
                );
            } catch (Throwable) {
                // Fall through to fail-closed baseline revision when no active session frame exists.
            }
        }

        return '0:0:0000000000000000';
    }

    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        $seen = [];

        if ($tenant !== null && $tenant->type() === 'account' && $tenant->id() !== null && $tenant->id() !== ''
            && $this->app->bound(RoleRepository::class)) {
            $roles = $this->app->make(RoleRepository::class);
            foreach ($roles->findAllForAccount($tenant->id()) as $role) {
                foreach ($roles->permissionsForRole($tenant->id(), $role['id']) as $permKey => $_) {
                    if (!isset($seen[$permKey])) {
                        $seen[$permKey] = true;
                        yield new PermissionDefinition($permKey, PermissionAuthority::Grants);
                    }
                }
            }
        }

        if ($this->app->bound(CompiledPermissionCatalog::class)) {
            $catalog = $this->app->make(CompiledPermissionCatalog::class);
            foreach ($catalog->permissions as $permKey => $_) {
                if (!isset($seen[$permKey])) {
                    $seen[$permKey] = true;
                    yield new PermissionDefinition($permKey, PermissionAuthority::Grants);
                }
            }
        }

        $host = $this->activeHostContext();
        if ($seen === [] && $host !== null) {
            try {
                if ($tenant?->type() === 'account' && $tenant->id() === $host->claims()['account_id']) {
                    foreach ($host->snapshot()['permissions'] as $permission => $grant) {
                        yield new PermissionDefinition($permission, PermissionAuthority::Grants);
                    }
                }
            } catch (Throwable) {
                // No active host snapshot; nothing to yield.
            }
        }
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $yielded = false;
        $delegate = $this->resolveDelegate();
        if ($delegate !== null) {
            foreach ($delegate->grants($subject, $scopes, $context) as $grant) {
                $yielded = true;
                yield $grant;
            }
        }

        if ($yielded) {
            return;
        }

        $host = $this->activeHostContext();
        if ($host === null) {
            return;
        }

        try {
            if (!$host->matches($context, $subject)) {
                return;
            }
            $snapshot = $host->snapshot();
            $claims = $host->claims();
            $scope = AccessScope::in($context->scope()->tenant);
            foreach ($scopes as $candidate) {
                if (!$scope->equals($candidate)) {
                    continue;
                }
                foreach ($snapshot['permissions'] as $permission => $grant) {
                    if ($grant['effect'] === 'allow' && ($grant['data_scope'] !== 'none'
                        || ($grant['condition']['include_member_of_group'] ?? false) === true)) {
                        yield Grant::of(
                            PermissionPattern::of($context->panel()->id(), $permission),
                            $this->id(),
                            $scope,
                            expiresAt: $snapshot['expires_at'] === null ? null : new DateTimeImmutable($snapshot['expires_at']),
                            fields: $grant + ['role_id' => $claims['active_role_id'] ?? null],
                        );
                    }
                }

                return;
            }
        } catch (Throwable) {
            // Host context not active; fail closed with empty grants.
        }
    }

    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $delegate = $this->resolveDelegate();
        if ($delegate === null) {
            return [];
        }

        return $delegate->roleGrants($subject, $scopes, $context);
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection
    {
        $delegate = $this->resolveDelegate();
        if ($delegate !== null) {
            $selection = $delegate->contextsCovering($subject, $key, $contextType, $context);
            if ($selection !== null && ($selection->isEverywhere() || $selection->contributions() !== [])) {
                return $selection;
            }
        }

        $host = $this->activeHostContext();
        if ($host === null) {
            return AssignmentScopeSelection::nowhere();
        }

        try {
            if (!$host->matches($context, $subject)) {
                return AssignmentScopeSelection::nowhere();
            }

            $claims = $host->claims();
            $snapshot = $host->snapshot();
            $grant = $snapshot['permissions'][$key->local()] ?? null;
            if (!is_array($grant) || ($grant['effect'] ?? null) !== 'allow'
                || (($grant['data_scope'] ?? 'none') === 'none' && ($grant['condition']['include_member_of_group'] ?? false) !== true)) {
                return AssignmentScopeSelection::nowhere();
            }

            $tenant = $context->scope()->tenant;
            $companyId = is_string($claims['company_id'] ?? null) && $claims['company_id'] !== '' ? $claims['company_id'] : null;
            $scopeRef = $companyId !== null && !in_array($grant['data_scope'], ['holding_all', 'holding_subtree'], true)
                ? AssignmentScopeRef::of('company', $companyId)
                : null;
            $scope = AccessScope::in($tenant, $scopeRef);

            $witness = Grant::of(
                PermissionPattern::of($context->panel()->id(), $key->local()),
                $this->id(),
                $scope,
                expiresAt: $snapshot['expires_at'] === null ? null : new DateTimeImmutable($snapshot['expires_at']),
                fields: $grant + ['role_id' => $claims['active_role_id'] ?? null],
            );

            if ($scopeRef === null) {
                return AssignmentScopeSelection::everywhere([$witness]);
            }

            return $contextType === $scopeRef->type()
                ? AssignmentScopeSelection::in([$scopeRef], [$witness])
                : AssignmentScopeSelection::nowhere();
        } catch (Throwable) {
            return AssignmentScopeSelection::nowhere();
        }
    }

    private function resolveDelegate(): ?TenantRoleAndGrantSource
    {
        if ($this->delegate !== null) {
            return $this->delegate;
        }

        if ($this->app->bound(TenantRoleAndGrantSource::class)) {
            return $this->app->make(TenantRoleAndGrantSource::class);
        }

        if ($this->app->bound(RoleRepository::class)
            && $this->app->bound(RoleAssignmentRepository::class)
            && $this->app->bound(ActiveRoleSessionRepository::class)
            && $this->app->bound(EpochFenceRepository::class)) {
            return new TenantRoleAndGrantSource(
                $this->app->make(RoleRepository::class),
                $this->app->make(RoleAssignmentRepository::class),
                $this->app->make(ActiveRoleSessionRepository::class),
                $this->app->make(EpochFenceRepository::class),
            );
        }

        return null;
    }

    private function activeHostContext(): ?FlexCrmAccessContext
    {
        if (!$this->app->bound(FlexCrmAccessContext::class)) {
            return null;
        }

        return $this->app->make(FlexCrmAccessContext::class);
    }
}
