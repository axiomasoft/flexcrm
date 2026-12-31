<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use Closure;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Wire\Client\WireClient;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignAppSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignBaseSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ConfirmSeatLeaseAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ReleaseAllUserSeatsAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ReleaseBaseSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ResolveOverQuotaSeatsAction;
use FlexCrm\Modules\Entitlements\Application\Actions\RevokeAppSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\TransferAppSeatAction;
use FlexCrm\Modules\Entitlements\Application\Queries\GetCatalogQuery;
use FlexCrm\Modules\Entitlements\Application\Queries\GetEntitlementSnapshotQuery;
use FlexCrm\Modules\Entitlements\Application\Queries\GetSubscriptionUsageQuery;
use FlexCrm\Modules\Entitlements\Application\Queries\ListAppSeatAssignmentsQuery;
use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Services\OverQuotaGraceTransitionService;
use FlexCrm\Modules\Entitlements\Application\Services\SeatCustodyReconcilerService;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Catalog\EntitlementsPermissionContributor;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatPoolRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerAuthorityVerifier;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerCoverageContributor;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerFeatureEvaluator;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\CentralTarifflerSnapshotPusher;
use FlexCrm\Sdk\CellModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Contracts\FeatureEvaluator;

/**
 * Declarative `Entitlements` module manifest and Control Plane DI composition (`ADR-N02`, `ADR-N17`, `ADR-N20`, `ADR-N39`).
 */
final class EntitlementsModuleManifest extends ServiceProvider implements CellModuleManifest
{
    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $cpConnection = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c
            ->make(DatabaseManager::class)
            ->connection((string) $c->make('config')->get('tariffler.connection', 'control_plane'));

        $this->app->singleton(
            CatalogRepository::class,
            static fn (Application $c): CatalogRepository => new PgCatalogRepository($cpConnection($c)),
        );
        $this->app->singleton(
            SeatPoolRepository::class,
            static fn (Application $c): SeatPoolRepository => new PgSeatPoolRepository($cpConnection($c)),
        );
        $this->app->singleton(
            SeatAllocationRepository::class,
            static fn (Application $c): SeatAllocationRepository => new PgSeatAllocationRepository($cpConnection($c)),
        );

        $this->app->singleton(
            Ed25519SnapshotSigner::class,
            static fn (): Ed25519SnapshotSigner => new Ed25519SnapshotSigner(new JcsCanonicalizer()),
        );

        $secretKeyResolver = static fn (Application $c): Closure => static function () use ($c): string {
            $keysDir = (string) $c->make('config')->get('tariffler.snapshot_signer.keys_dir', '/run/secrets/central/tariffler-ed25519');
            $activeKid = (string) $c->make('config')->get('tariffler.snapshot_signer.active_key_id', '');
            $path = rtrim($keysDir, '/').'/keys.json';
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Control Plane Ed25519 signing keyring is unavailable.');
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $encoded = is_array($decoded['keys'] ?? null) ? ($decoded['keys'][$activeKid] ?? null) : null;
            $seed = is_string($encoded) ? base64_decode($encoded, true) : false;
            if (!is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
                throw new RuntimeException('Active Ed25519 signing key seed is missing or invalid.');
            }
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $secret = sodium_crypto_sign_secretkey($pair);
            sodium_memzero($seed);
            sodium_memzero($pair);

            return $secret;
        };

        $this->app->singleton(ControlPlaneSeatAllocator::class, static fn (Application $c): ControlPlaneSeatAllocator => new ControlPlaneSeatAllocator(
            pools: $c->make(SeatPoolRepository::class),
            allocations: $c->make(SeatAllocationRepository::class),
            signer: $c->make(Ed25519SnapshotSigner::class),
            signingKid: (string) $c->make('config')->get('tariffler.snapshot_signer.active_key_id', 'flexcrm:ed25519:2026-12:entitlements-primary'),
            secretKeyProvider: $secretKeyResolver($c),
            leaseTtlSeconds: (int) $c->make('config')->get('tariffler.slots.over_quota.lease_ttl_seconds', ControlPlaneSeatAllocator::DEFAULT_LEASE_TTL_SECONDS),
        ));

        $this->app->singleton(SeatCustodyReconcilerService::class, static fn (Application $c): SeatCustodyReconcilerService => new SeatCustodyReconcilerService(
            allocator: $c->make(ControlPlaneSeatAllocator::class),
            pools: $c->make(SeatPoolRepository::class),
            allocations: $c->make(SeatAllocationRepository::class),
        ));

        $this->app->singleton(OverQuotaGraceTransitionService::class, static fn (Application $c): OverQuotaGraceTransitionService => new OverQuotaGraceTransitionService(
            pools: $c->make(SeatPoolRepository::class),
            allocations: $c->make(SeatAllocationRepository::class),
            signer: $c->make(Ed25519SnapshotSigner::class),
            signingKid: (string) $c->make('config')->get('tariffler.snapshot_signer.active_key_id', 'flexcrm:ed25519:2026-12:entitlements-primary'),
            secretKeyProvider: $secretKeyResolver($c),
        ));

        // Live Tariffler SPI bindings on `control_plane` connection (`S21`).
        $this->app->bind(AuthorityVerifier::class, FlexCrmTarifflerAuthorityVerifier::class);
        $this->app->singleton(FlexCrmTarifflerCoverageContributor::class);
        $this->app->bind(CoverageContributor::class, FlexCrmTarifflerCoverageContributor::class);
        $this->app->singleton(FlexCrmTarifflerFeatureEvaluator::class);
        $this->app->bind(FeatureEvaluator::class, FlexCrmTarifflerFeatureEvaluator::class);

        $this->app->singleton(
            CentralTarifflerSnapshotPusher::class,
            static fn (Application $c): CentralTarifflerSnapshotPusher => new CentralTarifflerSnapshotPusher(
                wireClient: $c->make(WireClient::class),
            ),
        );
    }

    public function moduleSlug(): string
    {
        return 'entitlements';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-entitlements';
    }

    public function ownedSchemas(): array
    {
        return ['entitlements'];
    }

    public function operationClasses(): array
    {
        return [
            GetCatalogQuery::class,
            GetSubscriptionUsageQuery::class,
            ListAppSeatAssignmentsQuery::class,
            GetEntitlementSnapshotQuery::class,
            AssignBaseSeatAction::class,
            ReleaseBaseSeatAction::class,
            AssignAppSeatAction::class,
            RevokeAppSeatAction::class,
            TransferAppSeatAction::class,
            ReleaseAllUserSeatsAction::class,
            ConfirmSeatLeaseAction::class,
            ResolveOverQuotaSeatsAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return EntitlementsServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [
            EntitlementsPermissionContributor::class,
        ];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
