<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Domain;

use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use InvalidArgumentException;

final class OrgIdentifier
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public const string UUID_V7_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public static function isUuidV7(string $value): bool
    {
        return preg_match(self::UUID_V7_PATTERN, $value) === 1;
    }

    public static function assertUuid(string $value, string $field): string
    {
        $normalized = strtolower($value);
        if (preg_match(self::UUID_PATTERN, $normalized) !== 1) {
            throw new OrgValidationException(sprintf('Field "%s" must be a lowercase canonical UUID.', $field));
        }

        return $normalized;
    }

    public static function companyLabel(string $companyId): string
    {
        $normalized = self::assertUuid($companyId, 'company_id');

        try {
            return LtreePathCodec::uuidToLabel($normalized, 'c_');
        } catch (InvalidArgumentException $e) {
            throw new OrgValidationException($e->getMessage(), previous: $e);
        }
    }

    public static function departmentLabel(string $departmentId): string
    {
        $normalized = self::assertUuid($departmentId, 'department_id');

        try {
            return LtreePathCodec::uuidToLabel($normalized, 'd_');
        } catch (InvalidArgumentException $e) {
            throw new OrgValidationException($e->getMessage(), previous: $e);
        }
    }
}
