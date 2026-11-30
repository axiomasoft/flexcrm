<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Actions\ResolveOrgSettingsAction;
use FlexCrm\Modules\OrgStructure\Application\Actions\SetOrgSettingAction;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgSettingsRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Domain\SettingsCascadeResolver;

final readonly class OrgSettingsCascadeService implements OrgSettingsCascadeInterface
{
    private SetOrgSettingAction $setter;
    private ResolveOrgSettingsAction $resolver;

    public function __construct(
        OrgTransactionPort $tx,
        OrgSettingsRepositoryPort $settings,
        SettingsCipherPort $cipher,
        SettingsCachePort $cache,
        SettingManifestDefaultsPort $manifestDefaults,
        UuidGeneratorPort $uuids,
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
