<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Closure;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Illuminate\Support\ServiceProvider;

// Central composes the metering port with the existing account entitlement authority.
final class AiMeteringAuthorityServiceProvider extends ServiceProvider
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
