<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCache;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipher;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Application\Services\OrgSettingsScopeGuard;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\SettingKey;
use FlexCrm\Modules\Organization\Domain\SettingScopeLevel;
use ValueError;

final readonly class SetOrgSettingAction
{
    public function __construct(
        private OrgTransaction $tx,
        private OrgSettingsRepository $settings,
        private SettingsCipher $cipher,
        private SettingsCache $cache,
        private UuidGenerator $uuids,
    ) {}

    public function execute(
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
            throw OrganizationProblems::validationFailed(sprintf('Invalid scope_level "%s".', $scopeLevel), previous: $e);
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
            $accountId, $rowId, $scope, $companyId, $userId, $validatedKey, $storedValue, $isSensitive, $updatedBy,
        ): void {
            $activeScope = $this->tx->scope();
            OrgSettingsScopeGuard::assertReadable($activeScope, $accountId, $companyId, $userId);
            if ($updatedBy !== $activeScope->actorId) {
                throw OrganizationProblems::validationFailed('The setting writer must match the active tenant actor.');
            }

            $this->settings->upsert(
                $rowId, $scope->value, $companyId, $userId, $validatedKey, $storedValue, $isSensitive, $updatedBy,
            );
            $this->tx->afterCommit(fn () => $this->cache->invalidateKey($accountId, $validatedKey));
        });
    }
}
