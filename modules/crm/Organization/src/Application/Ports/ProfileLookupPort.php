<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface ProfileLookupPort
{
    /**
     * @return array{version: int, attributes: array{
     *     email: string, phone: ?string, full_name: string, locale: string, timezone: string
     * }}
     */
    public function fetchProfile(string $identityId, int $minimumVersion, string $eventAccountId): array;
}
