<?php

declare(strict_types=1);

use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\SaasBilling\Infrastructure\SaasBillingServiceProvider;
use Illuminate\Support\ServiceProvider;

$root = dirname(__DIR__, 3).'/modules/central';
spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['Provisioning', 'GlobalIdentity', 'Entitlements', 'AiMetering', 'SaasBilling'] as $module) {
        $prefix = "FlexCrm\\Modules\\{$module}\\";
        if (str_starts_with($class, $prefix)) {
            $path = $root.'/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
});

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

return [
    GlobalIdentityServiceProvider::class,
    EntitlementsServiceProvider::class,
    CentralAiMeteringAuthorityServiceProvider::class,
    AiMeteringServiceProvider::class,
    ProvisioningServiceProvider::class,
    SaasBillingServiceProvider::class,
];
