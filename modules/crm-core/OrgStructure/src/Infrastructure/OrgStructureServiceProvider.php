<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Identity\MountedProfileWireKeys;
use FlexCrm\Modules\OrgStructure\Infrastructure\Search\NullSearchReadProjector;
use FlexCrm\Modules\OrgStructure\Infrastructure\Search\OrgSearchProvider;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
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
        $this->app->singleton(ControlPlaneIdentityWireClient::class, static function ($app): ControlPlaneIdentityWireClient {
            $protocol = $app->make(WireProtocol::class);
            $transport = new CurlWireTransport([
                'control-plane' => (string) config('org_structure.control_plane_wire_origin', getenv('FLEXCRM_CONTROL_PLANE_WIRE_ORIGIN') ?: ''),
            ], curl_init(...), curl_exec(...));

            return new ControlPlaneIdentityWireClient(new WireClient($protocol, $transport, $app->make(DatabaseManager::class)->getConnections(...)),
                $protocol->headers);
        });
        $this->app->singleton(OpaqueCursorCodec::class, static function (): OpaqueCursorCodec {
            $key = (string) config('app.key', '');

            return new OpaqueCursorCodec(str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key);
        });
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
