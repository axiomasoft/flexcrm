<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\ThreeTierEntitlementResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Identity\MountedProfileWireKeys;
use FlexCrm\Modules\OrgStructure\Infrastructure\Search\NullSearchReadProjector;
use FlexCrm\Modules\OrgStructure\Infrastructure\Search\OrgSearchProvider;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgMutationPolicy;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;

final class OrgStructureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app->make('config');
        $config->set('cache.limiter', $config->get('cache.limiter') ?? 'central');
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\OrgStructure\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        OrgStructureBindings::register($this->app);
        $this->app->bindIf(OrgMutationPolicy::class, OrgLocalPolicy::class);
        $this->app->bindIf(SearchReadProjectorPort::class, NullSearchReadProjector::class);
        $this->app->register(PluginsServiceProvider::class);
        OrgSearchProvider::registerPlugin($this->app);
        $this->app->singleton(WireProtocol::class, static fn (): WireProtocol => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'crm-core', signatureSuffix: 'Context-Sig'),
            new MountedProfileWireKeys(new FileSecrets((string) config('org_structure.wire_key_directory', '/run/secrets/crm-core/wire'))),
        ));
        $this->app->singleton(WireClient::class, static function ($app): WireClient {
            $transport = new CurlWireTransport([
                'control-plane' => (string) config('org_structure.control_plane_wire_origin', getenv('FLEXCRM_CONTROL_PLANE_WIRE_ORIGIN') ?: ''),
            ], curl_init(...), curl_exec(...));

            return new WireClient($app->make(WireProtocol::class), $transport, $app->make(DatabaseManager::class)->getConnections(...));
        });
        $this->app->singleton(ControlPlaneIdentityWireClient::class, static fn ($app): ControlPlaneIdentityWireClient =>
            new ControlPlaneIdentityWireClient($app->make(WireClient::class), $app->make(WireProtocol::class)->headers));
        $this->registerEntitlements();
        $this->app->singleton(OpaqueCursorCodec::class, static function (): OpaqueCursorCodec {
            $key = (string) config('app.key', '');

            return new OpaqueCursorCodec(str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key);
        });
    }

    private function registerEntitlements(): void
    {
        $this->app->singleton(Ed25519SnapshotVerifier::class);
        $this->app->when(Ed25519SnapshotVerifier::class)->needs(FileSecrets::class)->give(static fn (): FileSecrets =>
            new FileSecrets((string) config('org_structure.entitlement_public_keys', '/run/secrets/crm-core/tariffler-ed25519')));
        $this->app->singleton(TenantEntitlementCacheRepository::class, static fn ($app): TenantEntitlementCacheRepository =>
            new TenantEntitlementCacheRepository(static function (string $accountId) use ($app): array {
                $frame = $app->bound(OrgScopeFacility::ACTIVE) ? $app->make(OrgScopeFacility::ACTIVE) : null;
                if (!$frame instanceof OrgScopeFacility || $frame->isolation->identity->id !== $accountId
                    || ($binding = $frame->isolation->binding) === null) {
                    throw new TenantBindingMismatchException('No active entitlement cache binding.');
                }
                $scope = new ScopeContext(
                    'flexcrm', $accountId, $binding->incarnation, null, ScopeMode::System, [], null, null,
                    SchemaSearchPath::from(['org', 'pg_temp']), scopeGucNoun: 'company',
                    binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration),
                );

                return [
                    $app->make(DatabaseManager::class)->connection('tenant'),
                    $scope,
                    $frame->resource->route['database'],
                ];
            }));
        $this->app->bindIf(TariffGatePort::class, static fn ($app): ThreeTierEntitlementResolver => new ThreeTierEntitlementResolver(
            static fn () => $app->make('redis')->connection('central'),
            $app->make(WireClient::class),
            static fn (): WireContext => WireContext::fromClaims(
                $app->make(ControlPlaneClaims::class)->capture($app->make('request')),
                $app->make(WireProtocol::class)->headers,
                accountLevel: true,
            ),
            $app->make(TenantEntitlementCacheRepository::class),
            $app->make(Ed25519SnapshotVerifier::class),
        ));
    }

    public function boot(): void
    {
        foreach (['api-read' => 120, 'api-write' => 60] as $name => $limit) {
            if (RateLimiter::limiter($name) === null) {
                RateLimiter::for($name, static function (Request $request) use ($limit): Limit {
                    $proof = $request->attributes->get(OrgAccessProof::class);
                    $key = $proof instanceof OrgAccessProof ? $proof->accountId.':'.$proof->principalId : $request->ip();
                    return Limit::perMinute($limit)->by((string) $key);
                });
            }
        }
        $this->loadRoutesFrom($this->app->basePath('routes/api_org.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/wire_org.php'));
    }
}
