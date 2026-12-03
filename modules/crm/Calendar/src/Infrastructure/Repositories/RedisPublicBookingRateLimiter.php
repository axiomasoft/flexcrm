<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingRateLimiter;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Contracts\Redis\Factory;
use LogicException;

final readonly class RedisPublicBookingRateLimiter implements PublicBookingRateLimiter
{
    public function __construct(private Factory $redis, private ScopedDatabasePort $database) {}

    public function consume(string $token, string $ip): void
    {
        if ($this->database->isActive()) {
            throw new LogicException('Booking rate limits require transaction level zero.');
        }
        $digest = hash('sha256', $token);
        $prefix = 'calendar:public:{'.$digest.'}:';
        $retry = $this->redis->connection('cache')->eval(<<<'LUA'
            local retry = 0
            for i = 1, 2 do
                local hits = redis.call('INCR', KEYS[i])
                if hits == 1 then redis.call('EXPIRE', KEYS[i], 60) end
                if hits > tonumber(ARGV[i]) then retry = math.max(retry, redis.call('TTL', KEYS[i]), 1) end
            end
            return retry
            LUA, 2, $prefix.hash('sha256', $ip), $prefix.'all', 60, 300);
        if (!is_int($retry) && !is_string($retry)) {
            throw CalendarProblems::fromCode('cal.booking.unavailable', 503, 'Public booking is temporarily unavailable.');
        }
        if ((int) $retry > 0) {
            throw CalendarProblems::fromCode('cal.booking.rate_limited', 429, 'Public booking rate limit exceeded.');
        }
    }
}
