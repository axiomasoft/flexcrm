<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

readonly class PgOrgUserRepository implements OrgUserRepositoryPort
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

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
    public function syncProfileLww(string $userId, int $profileVersion, array $attributes): bool
    {
        $hasPhone = array_key_exists('phone', $attributes);
        $hasAvatar = array_key_exists('avatar_url', $attributes);

        $affected = $this->connections->connection()->update(
            <<<'SQL'
            UPDATE org.org_users
               SET profile_version = ?,
                   email = COALESCE(?, email),
                   phone = CASE WHEN ? THEN ? ELSE phone END,
                   full_name = COALESCE(?, full_name),
                   avatar_url = CASE WHEN ? THEN ? ELSE avatar_url END,
                   locale = COALESCE(?, locale),
                   timezone = COALESCE(?, timezone),
                   updated_at = clock_timestamp()
             WHERE id = ?
               AND profile_version < ?
            SQL,
            [
                $profileVersion,
                $attributes['email'] ?? null,
                $hasPhone ? 'true' : 'false',
                $hasPhone ? $attributes['phone'] : null,
                $attributes['full_name'] ?? null,
                $hasAvatar ? 'true' : 'false',
                $hasAvatar ? $attributes['avatar_url'] : null,
                $attributes['locale'] ?? null,
                $attributes['timezone'] ?? null,
                $userId,
                $profileVersion,
            ],
        );

        return $affected > 0;
    }
}
