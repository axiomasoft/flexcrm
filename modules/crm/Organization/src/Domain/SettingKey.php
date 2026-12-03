<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;


use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
final class SettingKey
{
    private const string KEY_PATTERN = '/\A[a-z0-9][a-z0-9._-]{1,127}\z/';

    public static function validateKey(string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw OrganizationProblems::validationFailed(sprintf('Invalid setting_key "%s".', $key));
        }

        return $key;
    }

    public static function validateScopeTarget(SettingScopeLevel $scope, ?string $companyId, ?string $userId): void
    {
        match ($scope) {
            SettingScopeLevel::Account => ($companyId === null && $userId === null)
                ?: throw OrganizationProblems::validationFailed('Account settings require null company_id and user_id.'),
            SettingScopeLevel::Company => ($companyId !== null && $userId === null)
                ?: throw OrganizationProblems::validationFailed('Company settings require company_id and null user_id.'),
            SettingScopeLevel::User => ($companyId !== null && $userId !== null)
                ?: throw OrganizationProblems::validationFailed('User settings require both company_id and user_id.'),
        };

        if ($companyId !== null) {
            OrgIdentifier::assertUuid($companyId, 'company_id');
        }
        if ($userId !== null) {
            OrgIdentifier::assertUuid($userId, 'user_id');
        }
    }
}
