<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\CacheKeySaltProvider;
use Illuminate\Contracts\Container\Container;

final readonly class ActiveRoleCacheKeySaltProvider implements CacheKeySaltProvider
{
    public function __construct(private Container $app) {}

    public function saltDimensions(EvaluationContext $context): array
    {
        $host = $this->app->make(FlexCrmAccessContext::class);
        $claims = $host->claims();
        $snapshot = $host->snapshot();

        return ['active_role' => self::digest([
            $claims['account_id'], $claims['company_id'], $claims['principal_type'], $claims['principal_id'],
            $claims['active_role_id'], $snapshot['role_revision'], $snapshot['policy_epoch'],
            $snapshot['access_epoch'], $snapshot['org_scope_epoch'], $claims['agent_id'], $claims['tool_allowlist_hash'],
            $snapshot['hierarchy_epoch'], $snapshot['assignment_id'], $snapshot['session_id'], $snapshot['session_epoch'],
        ])];
    }

    /** @param list<string|int|null> $dimensions */
    public static function digest(array $dimensions): string
    {
        $hash = hash_init('sha256');
        foreach ($dimensions as $dimension) {
            $value = (string) $dimension;
            hash_update($hash, $dimension === null ? "\x00" : "\x01".pack('N', strlen($value)).$value);
        }

        return hash_final($hash);
    }
}
