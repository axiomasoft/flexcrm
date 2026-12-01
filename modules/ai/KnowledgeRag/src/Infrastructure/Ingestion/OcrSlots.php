<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Ingestion;

use Illuminate\Contracts\Redis\Factory;

final readonly class OcrSlots
{
    private const string ACQUIRE = <<<'LUA'
        if redis.call('SCARD', KEYS[1]) >= 2 then return 0 end
        return redis.call('SADD', KEYS[1], ARGV[1])
        LUA;

    public function __construct(private Factory $redis) {}

    public function acquire(string $account): ?string
    {
        $token = bin2hex(random_bytes(16));
        $acquired = $this->redis->connection()->eval(self::ACQUIRE, 1, self::key($account), $token);

        return (int) $acquired === 1 ? $token : null;
    }

    public function release(string $account, string $token): void
    {
        $this->redis->connection()->srem(self::key($account), $token);
    }

    private static function key(string $account): string
    {
        return 'ai:rag:ocr:'.hash('sha256', $account);
    }
}
