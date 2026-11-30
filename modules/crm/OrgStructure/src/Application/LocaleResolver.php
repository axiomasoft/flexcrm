<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Services\LocaleResolutionService;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;

final readonly class LocaleResolver
{
    public function __construct(private LocaleResolutionService $service) {}

    public static function cacheKey(string $account, string $user): string
    {
        return LocaleResolutionService::cacheKey($account, $user);
    }

    public function resolve(OrgActorContext $actor): string
    {
        return $this->service->resolve($actor);
    }
}
