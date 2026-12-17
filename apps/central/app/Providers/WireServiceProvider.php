<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Identity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Infrastructure\IdentityWireEndpoint;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class WireServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WireProtocol::class, static fn (Application $app): WireProtocol => self::protocol($app));
        $this->app->bind(TenantInvitationAcceptor::class, CrmTenantInvitationAcceptor::class);
        $this->app->when(CrmTenantInvitationAcceptor::class)->needs(WireClient::class)->give(
            static fn (Application $app): WireClient => new WireClient(
                $app->make(WireProtocol::class),
                new CurlWireTransport(['crm' => $app['config']->string('auth_idp.crm_wire_origin')], curl_init(...), curl_exec(...)),
                $app->make(DatabaseManager::class)->getConnections(...),
            ),
        );
        // The IdP also accepts mint-assertion from its dedicated edge issuer.
        $this->app->when(IdentityWireEndpoint::class)->needs(WireProtocol::class)->give(
            static fn (Application $app): WireProtocol => self::protocol($app, [$app['config']->string('auth_idp.wire_edge_issuer')]),
        );
    }

    /** @param list<string> $extraIssuers */
    private static function protocol(Application $app, array $extraIssuers = []): WireProtocol
    {
        $config = $app->make('config');
        $central = $config->string('wire.control_plane_cell');
        $headers = new WireHeaderConfig(
            'FlexCrm', $central, [...$config->array('wire.cells'), ...$extraIssuers], $central,
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        );

        return new WireProtocol(
            $headers,
            new MountedWireKeys(new FileSecrets($config->string('auth_idp.wire_key_directory'))),
            nonceStore: new CentralWireNonceStore($app->make(Factory::class)),
        );
    }
}
