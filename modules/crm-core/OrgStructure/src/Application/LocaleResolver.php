<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

final readonly class LocaleResolver
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private OrgSettingsCascadeInterface $settings,
        private PgConnectionResolver $connections,
        private CacheFactory $caches,
    ) {}

    public static function cacheKey(string $account, string $user): string
    {
        return 't:'.$account.':locale:'.$user;
    }

    public function resolve(OrgActorContext $actor): string
    {
        $load = function () use ($actor): string {
            $this->assertScope($actor);
            $setting = $this->settings->resolve($actor->accountId, 'locale', $actor->companyId, $actor->actorId);
            if (!$setting?->isSensitive && $setting?->resolvedFromScope !== 'manifest' && is_string($setting?->value) && $setting->value !== '') {
                return $setting->value;
            }

            $locale = $this->connections->connection()->table('org.org_users')->where('id', $actor->actorId)->whereNull('deleted_at')->value('locale');

            return is_string($locale) && $locale !== '' ? $locale : 'ru';
        };
        if ($this->transactions->isActive()) {
            return $load();
        }

        $this->transactions->run(fn () => $this->assertScope($actor));
        $cache = $this->caches->store('tenant');
        $key = self::cacheKey($actor->accountId, $actor->actorId);
        $cached = $cache->get($key);
        if (is_array($cached) && ($cached['company_id'] ?? null) === $actor->companyId && is_string($cached['locale'] ?? null)) {
            return $cached['locale'];
        }
        $locale = $this->transactions->run($load);
        $cache->put($key, ['company_id' => $actor->companyId, 'locale' => $locale], 30);

        return $locale;
    }

    private function assertScope(OrgActorContext $actor): void
    {
        $scope = $this->transactions->scope();
        if ($scope->accountId !== $actor->accountId || $scope->actorId !== $actor->actorId || $scope->scopeId !== $actor->companyId) {
            throw new WireError('tenant_scope_mismatch', 403, 'Locale lookup is outside the verified scope.');
        }
    }
}
