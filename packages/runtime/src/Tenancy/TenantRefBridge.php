<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use InvalidArgumentException;

final readonly class TenantRefBridge
{
    public function __construct(private string $domainTenantRef, private string $vaulterHostUuid)
    {
        if ($domainTenantRef === '' || strlen($domainTenantRef) > 128
            || preg_match('/[\x00-\x20\x7f]/', $domainTenantRef) === 1) {
            throw new InvalidArgumentException('Invalid domain tenant reference.');
        }
        if (!self::isUuidV7($vaulterHostUuid)) {
            throw new InvalidArgumentException('The file custody host reference requires a canonical UUIDv7.');
        }
    }

    public static function isUuidV7(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $value) === 1;
    }

    public function toDomainTenantRef(): string
    {
        return $this->domainTenantRef;
    }

    public function toVaulterHostUuid(): string
    {
        return $this->vaulterHostUuid;
    }
}
