<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;

interface InstalledAppRepository
{
    #[\NoDiscard]
    public function findBySlug(string $accountId, string $slug): ?InstalledApp;

    #[\NoDiscard]
    public function findByAppCode(string $accountId, string $appCode): ?InstalledApp;

    /**
     * @return list<InstalledApp>
     */
    #[\NoDiscard]
    public function listForAccount(string $accountId): array;

    public function save(InstalledApp $app): void;

    public function appendLifecycleEvent(AppLifecycleEvent $event): void;
}
