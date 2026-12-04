<?php

declare(strict_types=1);

use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\Identity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\Schedule\TarifflerDunningSyncBridge;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ServiceProvider;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Laravel\Http\ContextRequestBoundary;

// Central composes the metering port with the existing account entitlement authority.
if (!class_exists(CentralAiMeteringAuthorityServiceProvider::class, false)) {
    final class CentralAiMeteringAuthorityServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(TarifflerAuthority::class, static fn ($app) => new class(
                $app->make(CentralDatabase::class), $app->make(SnapshotAuthorityGrants::class), $app->make(AuthorityContext::class),
            ) implements TarifflerAuthority {
                public function __construct(
                    private readonly CentralDatabase $database,
                    private readonly SnapshotAuthorityGrants $grants,
                    private readonly AuthorityContext $context,
                ) {}

                public function run(string $account, string $action, ?string $key, Closure $operation): mixed
                {
                    $grant = $this->grants->forAccount($this->database->verified(), $account, $key ?? $action);

                    return $this->context->withVerifiedGrant(new AuthorityGrant(
                        $grant->spaceId, $account, $grant->actorType, $grant->actorId, $action,
                        null, $key, $grant->authorityEpoch, $grant->sourceSequence, $grant->checkedAt,
                        $grant->expiresAt, hash('sha256', $grant->digest."\n".$action),
                    ), $operation);
                }
            });
        }
    }
}

if (!class_exists(CentralBillingEntitlementsServiceProvider::class, false)) {
    final class CentralBillingEntitlementsServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->when(TarifflerDunningSyncBridge::class)->needs(Closure::class)
                ->give(static function ($app): Closure {
                    $overrides = $app->make(AccountOverrideService::class);

                    return static function (
                        string $account, string $key, string $feature, string $state, DateTimeImmutable $from,
                        int $revision, string $operation, AdminProof $proof, Ref $evidence,
                    ) use ($overrides): ?string {
                        if ($state === 'active') {
                            return $overrides->revoke(
                                $account, $key, $from, null, $revision, $operation, $proof, 'dunning_cleared', $evidence,
                            )->resultRef;
                        }

                        return $overrides->set(
                            $account, $key, $feature, OverrideAction::LocalBlock, $from, null,
                            $revision, $operation, $proof, $proof->actor, $evidence,
                        )->resultRef;
                    };
                });
        }
    }
}

if (!class_exists(CentralContextBoundaryServiceProvider::class, false)) {
    final class CentralContextBoundaryServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->singleton(ContextRequestBoundary::class, static function ($app): ContextRequestBoundary {
                $runtime = $app->bound(TenantRuntime::class)
                    ? $app->make(TenantRuntime::class)
                    : new class implements TenantRuntime {
                        public function current(): ContextState
                        {
                            return ContextState::central(new Purpose('central:http'));
                        }

                        public function enter(Selection $selection, Purpose $purpose): FrameToken
                        {
                            return new FrameToken('central');
                        }

                        public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
                        {
                            return $callback($this->current());
                        }

                        public function restore(FrameToken $token): void {}
                    };

                return new ContextRequestBoundary(
                    $runtime,
                    $app,
                    static fn (): Selection => Selection::central(),
                );
            });
        }
    }
}

if (!class_exists(CentralTarifflerMigrationPrunerServiceProvider::class, false)) {
    final class CentralTarifflerMigrationPrunerServiceProvider extends ServiceProvider
    {
        public function boot(): void
        {
            $prune = static function (Migrator $migrator): void {
                $ref = new ReflectionProperty($migrator, 'paths');
                $paths = array_values(array_filter(
                    $migrator->paths(),
                    static fn (string $path): bool => !str_contains(str_replace('\\', '/', $path), '/tariffler/')
                        && !str_contains(str_replace('\\', '/', realpath($path) ?: $path), '/tariffler/'),
                ));
                $ref->setValue($migrator, $paths);
            };

            $this->app->booted(function () use ($prune): void {
                $this->app->afterResolving('migrator', $prune);
                if ($this->app->resolved('migrator')) {
                    $prune($this->app->make('migrator'));
                }
            });
        }
    }
}

return [
    CentralContextBoundaryServiceProvider::class,
    GlobalIdentityServiceProvider::class,
    EntitlementsServiceProvider::class,
    CentralTarifflerMigrationPrunerServiceProvider::class,
    CentralAiMeteringAuthorityServiceProvider::class,
    AiMeteringServiceProvider::class,
    ProvisioningServiceProvider::class,
    SaasBillingServiceProvider::class,
    CentralBillingEntitlementsServiceProvider::class,
];
