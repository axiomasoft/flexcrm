<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Ports\OrgSettingsRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Domain\SettingKey;
use FlexCrm\Modules\OrgStructure\Domain\SettingScopeLevel;
use FlexCrm\Modules\OrgStructure\Domain\SettingsCascadeResolver;
use ValueError;

final readonly class OrgSettingsCascadeService implements OrgSettingsCascadeInterface
{
    public function __construct(
        private OrgTransactionPort $tx,
        private OrgSettingsRepositoryPort $settings,
        private SettingsCipherPort $cipher,
        private SettingsCachePort $cache,
        private SettingManifestDefaultsPort $manifestDefaults,
        private UuidGeneratorPort $uuids,
        private SettingsCascadeResolver $resolver = new SettingsCascadeResolver(),
    ) {}

    public function setSetting(
        OrgActorContext $context,
        string $scopeLevel,
        string $settingKey,
        mixed $value,
        ?string $companyId = null,
        ?string $userId = null,
        bool $isSensitive = false,
    ): void {
        try {
            $scope = SettingScopeLevel::from($scopeLevel);
        } catch (ValueError $e) {
            throw new OrgValidationException(sprintf('Invalid scope_level "%s".', $scopeLevel), previous: $e);
        }

        $validatedKey = SettingKey::validateKey($settingKey);
        $accountId = OrgIdentifier::assertUuid($context->accountId, 'account_id');
        SettingKey::validateScopeTarget($scope, $companyId, $userId);
        $companyId = $companyId !== null ? OrgIdentifier::assertUuid($companyId, 'company_id') : null;
        $userId = $userId !== null ? OrgIdentifier::assertUuid($userId, 'user_id') : null;

        $storedValue = $isSensitive
            ? $this->cipher->encrypt($value, $accountId, $scope->value, $companyId, $userId, $validatedKey)
            : $value;
        $rowId = $this->uuids->nextUuidV7();
        $updatedBy = $context->actorId !== '' ? OrgIdentifier::assertUuid($context->actorId, 'actor_id') : null;

        $this->tx->run(function () use (
            $accountId,
            $rowId,
            $scope,
            $companyId,
            $userId,
            $validatedKey,
            $storedValue,
            $isSensitive,
            $updatedBy,
        ): void {
            $this->assertReadableScope($accountId, $companyId, $userId);
            if ($updatedBy !== $this->tx->scope()->actorId) {
                throw new OrgValidationException('The setting writer must match the active tenant actor.');
            }

            $this->settings->upsert(
                $rowId,
                $scope->value,
                $companyId,
                $userId,
                $validatedKey,
                $storedValue,
                $isSensitive,
                $updatedBy,
            );
            $this->tx->afterCommit(fn () => $this->cache->invalidateKey($accountId, $validatedKey));
        });
    }

    public function resolve(
        string $accountId,
        string $settingKey,
        ?string $companyId = null,
        ?string $userId = null,
    ): ?ResolvedSetting {
        $aid = OrgIdentifier::assertUuid($accountId, 'account_id');
        $key = SettingKey::validateKey($settingKey);
        $cid = $companyId !== null ? OrgIdentifier::assertUuid($companyId, 'company_id') : null;
        $uid = $userId !== null ? OrgIdentifier::assertUuid($userId, 'user_id') : null;

        if ($uid !== null && $cid === null) {
            throw new OrgValidationException('User-level settings lookup requires company_id.');
        }

        $read = function () use ($aid, $key, $cid, $uid): ?ResolvedSetting {
            $this->assertReadableScope($aid, $cid, $uid);
            $entries = $this->settings->findCascadeEntries($key, $cid, $uid);

            return $this->resolver->resolve(
                $key,
                $this->decodeEntry($entries['user'], $aid, SettingScopeLevel::User->value, $cid, $uid, $key),
                $this->decodeEntry($entries['company'], $aid, SettingScopeLevel::Company->value, $cid, null, $key),
                $this->decodeEntry($entries['account'], $aid, SettingScopeLevel::Account->value, null, null, $key),
                $this->manifestDefaults->defaultFor($key),
            );
        };

        if ($this->tx->isActive()) {
            return $this->tx->run($read);
        }

        $this->tx->run(fn () => $this->assertReadableScope($aid, $cid, $uid));
        $cached = $this->cache->get($aid, $key, $cid, $uid);
        if ($cached['hit']) {
            return $cached['setting'];
        }

        $resolved = $this->tx->run($read);
        $this->cache->put($cached['cacheKey'], $resolved);

        return $resolved;
    }

    private function assertReadableScope(string $accountId, ?string $companyId, ?string $userId): void
    {
        $scope = $this->tx->scope();
        if ($scope->accountId !== $accountId
            || ($companyId !== null && !in_array($companyId, $scope->visibleScopeIds, true))
            || ($userId !== null && $userId !== $scope->actorId)) {
            throw new OrgValidationException('The active tenant scope does not authorize this setting target.');
        }
    }

    public function resolveLocale(string $accountId, ?string $companyId = null, ?string $userId = null): string
    {
        $resolved = $this->resolve($accountId, 'locale', $companyId, $userId);
        if ($resolved !== null && is_string($resolved->value) && $resolved->value !== '') {
            return $resolved->value;
        }

        return 'ru';
    }

    /**
     * @param  array{value: mixed, is_sensitive: bool}|null  $entry
     * @return array{value: mixed, is_sensitive: bool}|null
     */
    private function decodeEntry(
        ?array $entry,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): ?array {
        if ($entry === null) {
            return null;
        }

        if (!$entry['is_sensitive']) {
            return $entry;
        }

        if (!is_array($entry['value'])) {
            throw new OrgValidationException('Corrupted sensitive setting envelope.');
        }

        return [
            'value' => $this->cipher->decrypt($entry['value'], $accountId, $scopeLevel, $companyId, $userId, $settingKey),
            'is_sensitive' => true,
        ];
    }
}
