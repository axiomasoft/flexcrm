<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Billing\Infrastructure\Schedule\TarifflerDunningSyncBridge;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use Illuminate\Support\ServiceProvider;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;

final class BillingEntitlementsServiceProvider extends ServiceProvider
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
