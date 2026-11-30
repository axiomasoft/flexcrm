<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface OrgUserRepositoryPort
{
    /**
     * @param  array{
     *     email?: string,
     *     phone?: ?string,
     *     full_name?: string,
     *     avatar_url?: ?string,
     *     locale?: string,
     *     timezone?: string
     * }  $attributes
     */
    public function syncProfileLww(string $userId, int $profileVersion, array $attributes): bool;
}
