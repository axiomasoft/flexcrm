<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\SettingsCascade;

final readonly class LocaleResolutionService
{
    public function __construct(
        private OrgTransaction $transactions,
        private SettingsCascade $settings,
        private OrgMemberRepository $members,
        private OrgCache $cache,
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

            $locale = $this->members->findUserLocale($actor->actorId);

            return is_string($locale) && $locale !== '' ? $locale : 'ru';
        };
        if ($this->transactions->isActive()) {
            return $load();
        }

        $this->transactions->run(fn () => $this->assertScope($actor));
        $key = self::cacheKey($actor->accountId, $actor->actorId);
        $cached = $this->cache->get($key);
        if (is_array($cached) && ($cached['company_id'] ?? null) === $actor->companyId && is_string($cached['locale'] ?? null)) {
            return $cached['locale'];
        }
        $locale = $this->transactions->run($load);
        $this->cache->put($key, ['company_id' => $actor->companyId, 'locale' => $locale], 30);

        return $locale;
    }

    private function assertScope(OrgActorContext $actor): void
    {
        $scope = $this->transactions->scope();
        if ($scope->accountId !== $actor->accountId || $scope->actorId !== $actor->actorId || $scope->scopeId !== $actor->companyId) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
    }
}
