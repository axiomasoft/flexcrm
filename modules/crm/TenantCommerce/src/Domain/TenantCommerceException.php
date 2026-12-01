<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Domain;

use RuntimeException;

final class TenantCommerceException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status)
    {
        parent::__construct($errorCode);
    }

    public static function denied(): self
    {
        return new self('authorization_denied', 403);
    }

    public static function missing(): self
    {
        return new self('resource_not_found', 404);
    }

    public static function invalid(): self
    {
        return new self('validation_failed', 422);
    }

    public static function conflict(): self
    {
        return new self('commerce_state_conflict', 409);
    }
}
