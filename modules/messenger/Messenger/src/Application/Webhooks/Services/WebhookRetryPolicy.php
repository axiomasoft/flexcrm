<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Services;

use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;

final class WebhookRetryPolicy
{
    public const int MAX_ATTEMPTS = 10;
    private const int WINDOW = 86400;

    public static function decide(DeliveryResult $result, int $attempt, int $started, int $now): array
    {
        $status = $result->status;
        if ($result->uncertain) {
            return ['delivering', null];
        }
        if ($result->error === null && $status >= 200 && $status < 300) {
            return ['succeeded', null];
        }
        if ($attempt >= self::MAX_ATTEMPTS || ($status !== null && $status !== 429 && $status < 500)) {
            return ['dead_lettered', null];
        }

        $maximum = min(21600, 60 * (1 << max(0, $attempt - 1)));
        $delay = max(random_int(intdiv($maximum, 2), $maximum), $result->retryAfterSeconds ?? 0);

        return $delay >= $started + self::WINDOW - $now ? ['dead_lettered', null] : ['retrying', $delay];
    }
}
