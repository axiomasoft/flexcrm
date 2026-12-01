<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets};
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\SignedCommsEntitlements;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class CommsRuntimeBindings
{
    /**
     * Both cells use the existing signed Comms identity.
     *
     * @param array<string, string> $peers
     */
    public static function register(Application $app, array $peers): void
    {
        if (!$app->bound(TariffGatePort::class)) {
            $app->scoped(TariffGatePort::class, static fn ($app): SignedCommsEntitlements => new SignedCommsEntitlements(
                $app->make('redis'), new FileSecrets((string) (getenv('COMMS_ENTITLEMENT_KEY_DIR') ?: '/run/secrets/comms/entitlements')),
                $app->make(ConnectionHygiene::class), new JcsCanonicalizer(),
            ));
        }
        $app->bindIf(WireClient::class, static fn ($app) => new WireClient(
            new WireProtocol(self::wireHeaders(), new MountedWireKeys(self::wireSecrets())),
            new CurlWireTransport($peers, curl_init(...), curl_exec(...)),
            $app->make(DatabaseManager::class)->getConnections(...),
        ));
    }

    public static function workerScope(Application $app, string $account, ?string $company): ScopeContext
    {
        if ($company === null || !Uuid::isValid($company)) {
            throw new RuntimeException('A Comms job requires its verified company.');
        }
        $scope = $app->make(AuditProcessScope::class)->resolve($company);
        if ($scope->accountId !== $account) {
            throw new RuntimeException('A Comms job is outside the worker account.');
        }

        return $scope;
    }

    public static function wireIdentity(ScopeContext $scope, string $peer): WireContext
    {
        if ($scope->scopeId === null || !Uuid::isValid($scope->scopeId)) {
            throw new RuntimeException('A scoped company is required to call Wire.');
        }
        $claims = json_decode(self::wireSecrets()->read('worker-'.$scope->scopeId.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['audience_cell'] = $peer;
        $context = WireContext::fromClaims($claims, self::wireHeaders());
        if ($context->accountId !== $scope->accountId || $context->incarnation !== $scope->incarnation
            || $context->companyId !== $scope->scopeId || $context->issuerCell !== 'comms' || $context->companyMode->isSystem()) {
            throw new RuntimeException('Mounted Wire identity is outside the job scope.');
        }

        return $context;
    }

    private static function wireHeaders(): WireHeaderConfig
    {
        return new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig');
    }

    private static function wireSecrets(): FileSecrets
    {
        return new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'));
    }
}
