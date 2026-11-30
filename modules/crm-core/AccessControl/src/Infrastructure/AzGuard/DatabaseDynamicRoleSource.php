<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Attributes\AsSource;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;

#[AsSource('dynamic_roles')]
final readonly class DatabaseDynamicRoleSource implements DynamicRoleSource, ProvidesPermissions, DescribesSchema
{
    public function __construct(private Container $app) {}

    public function id(): string { return 'dynamic_roles'; }

    public function volatility(): Volatility { return Volatility::Stable; }

    public function isDynamic(): bool { return true; }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        return new SourceDescription($this->id(), self::class,
            [DynamicRoleSource::class, ProvidesGrants::class, FiltersQueries::class, ProvidesPermissions::class, DescribesSchema::class],
            true, 'Active role permission matrix', volatility: $this->volatility());
    }

    public function catalogRevision(EvaluationContext $context): int|string
    {
        $host = $this->app->make(FlexCrmAccessContext::class);

        return $host->claims()['active_role_id'].':'.$host->snapshot()['role_revision'];
    }

    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        $host = $this->app->make(FlexCrmAccessContext::class);
        if ($tenant?->type() !== 'account' || $tenant->id() !== $host->claims()['account_id']) {
            return;
        }
        foreach ($host->snapshot()['permissions'] as $permission => $grant) {
            yield new PermissionDefinition($permission, PermissionAuthority::Grants);
        }
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $host = $this->app->make(FlexCrmAccessContext::class);
        if (!$host->matches($context, $subject)) {
            return;
        }
        $snapshot = $host->snapshot();
        $scope = AccessScope::in($context->scope()->tenant);
        foreach ($scopes as $candidate) {
            if (!$scope->equals($candidate)) {
                continue;
            }
            foreach ($snapshot['permissions'] as $permission => $grant) {
                if ($grant['effect'] === 'allow' && ($grant['data_scope'] !== 'none'
                    || ($grant['condition']['include_member_of_group'] ?? false) === true)) {
                    yield Grant::of(PermissionPattern::of($context->panel()->id(), $permission), $this->id(), $scope,
                        expiresAt: $snapshot['expires_at'] === null ? null : new DateTimeImmutable($snapshot['expires_at']), fields: $grant);
                }
            }
            return;
        }
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection
    {
        $matching = [];
        foreach ($this->grants($subject, [AccessScope::in($context->scope()->tenant)], $context) as $grant) {
            if ($grant->pattern->covers($key)) {
                $matching[] = $grant;
            }
        }

        return $matching === [] ? AssignmentScopeSelection::nowhere() : AssignmentScopeSelection::everywhere($matching);
    }
}
