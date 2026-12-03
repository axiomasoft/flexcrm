<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexCrm\Modules\Organization\Application\Actions\ResolveOrgSettingsAction;
use FlexCrm\Modules\Organization\Application\Actions\SetOrgSettingAction;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\SettingManifestDefaults;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCache;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipher;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\ResolvedSetting;
use FlexCrm\Modules\Organization\Contracts\SettingsCascade;
use FlexCrm\Modules\Organization\Domain\SettingsCascadeResolver;

final readonly class OrgSettingsCascadeService implements SettingsCascade
{
    private SetOrgSettingAction $setter;
    private ResolveOrgSettingsAction $resolver;

    public function __construct(
        OrgTransaction $tx,
        OrgSettingsRepository $settings,
        SettingsCipher $cipher,
        SettingsCache $cache,
        SettingManifestDefaults $manifestDefaults,
        UuidGenerator $uuids,
        SettingsCascadeResolver $cascadeResolver = new SettingsCascadeResolver(),
    ) {
        $this->setter = new SetOrgSettingAction($tx, $settings, $cipher, $cache, $uuids);
        $this->resolver = new ResolveOrgSettingsAction($tx, $settings, $cipher, $cache, $manifestDefaults, $cascadeResolver);
    }

    public function setSetting(
        OrgActorContext $context,
        string $scopeLevel,
        string $settingKey,
        mixed $value,
        ?string $companyId = null,
        ?string $userId = null,
        bool $isSensitive = false,
    ): void {
        $this->setter->execute($context, $scopeLevel, $settingKey, $value, $companyId, $userId, $isSensitive);
    }

    public function resolve(
        string $accountId,
        string $settingKey,
        ?string $companyId = null,
        ?string $userId = null,
    ): ?ResolvedSetting {
        return $this->resolver->execute($accountId, $settingKey, $companyId, $userId);
    }

    public function resolveLocale(string $accountId, ?string $companyId = null, ?string $userId = null): string
    {
        $resolved = $this->resolve($accountId, 'locale', $companyId, $userId);
        if ($resolved !== null && is_string($resolved->value) && $resolved->value !== '') {
            return $resolved->value;
        }

        return 'ru';
    }
}
