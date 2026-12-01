<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Access\Repositories;

use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessQuota;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use LogicException;

final class PgSmartProcessQuota implements SmartProcessQuota
{
    public function change(ConnectionInterface $db, int $delta, ?string $limit): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Quota updates must share the entity transaction.');
        }
        try {
            $count = $db->selectOne('SELECT access.consume_entity_quota_v1(?::integer, ?::numeric) AS count', [$delta, $limit], false)->count ?? null;
            if ((!is_string($count) && !is_int($count)) || preg_match('/\A[0-9]+\z/', (string) $count) !== 1) {
                throw new SmartProcessProblem('quota_counter_unavailable', 503);
            }
        } catch (QueryException $error) {
            throw match (true) {
                ($error->errorInfo[0] ?? '') === 'P0001' && str_contains($error->errorInfo[2] ?? '', 'quota_exceeded')
                    => new SmartProcessProblem('quota_exceeded', 402),
                ($error->errorInfo[0] ?? '') === '42501' && str_contains($error->errorInfo[2] ?? '', 'tariff_feature_disabled')
                    => new SmartProcessProblem('tariff_feature_disabled', 403),
                default => $error,
            };
        }
    }
}
