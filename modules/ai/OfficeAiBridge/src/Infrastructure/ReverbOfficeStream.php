<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Http\Client\Factory as Http;
use InvalidArgumentException;
use RuntimeException;

final readonly class ReverbOfficeStream
{
    public function __construct(private Redis $redis, private Http $http) {}

    public static function channel(string $account, string $session): string
    {
        $hex = str_replace('-', '', $account);
        if (!preg_match('/\A[0-9a-f]{32}\z/', $hex) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $session)) {
            throw new InvalidArgumentException('Invalid Office stream address.');
        }

        return 'private-acc.'.$hex.'.ai.session.'.$session;
    }

    public function publish(string $account, string $session, array $frame): void
    {
        $channel = self::channel($account, $session);
        $key = 'vaulter:ai:stream:'.str_replace('-', '', $account).':'.$session;
        $data = json_encode($frame, JSON_THROW_ON_ERROR);
        $redis = $this->redis->connection();
        $redis->eval(<<<'LUA'
            local id = redis.call('XADD', KEYS[1], 'MAXLEN', '~', '1000', '*', 'event', ARGV[1])
            redis.call('EXPIRE', KEYS[1], 3600)
            return id
            LUA, 1, $key, $data);

        [$app, $public, $secret] = $this->credentials();
        $path = '/apps/'.rawurlencode($app).'/events';
        $body = json_encode(['name' => 'ai.session.event', 'channels' => [$channel], 'data' => $data], JSON_THROW_ON_ERROR);
        $query = http_build_query([
            'auth_key' => $public, 'auth_timestamp' => time(), 'auth_version' => '1.0', 'body_md5' => md5($body),
        ], encoding_type: PHP_QUERY_RFC3986);
        $signature = hash_hmac('sha256', "POST\n".$path."\n".$query, $secret);
        $origin = config('vaulter-ai.reverb.origin');
        if (!is_string($origin) || !preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]+)?\z~', $origin)) {
            throw new RuntimeException('Missing Office Reverb origin.');
        }
        $this->http->withOptions(['allow_redirects' => false])->connectTimeout(1)->timeout(2)->withBody($body, 'application/json')
            ->post($origin.$path.'?'.$query.'&auth_signature='.$signature)->throw();
    }

    public function authorize(string $socket, string $channel): string
    {
        [, $public, $secret] = $this->credentials();

        return $public.':'.hash_hmac('sha256', $socket.':'.$channel, $secret);
    }

    /** @return array{string,string,string} */
    private function credentials(): array
    {
        $credentials = config('vaulter-ai.reverb');
        foreach (['app_id', 'key', 'secret'] as $field) {
            if (!is_string($credentials[$field] ?? null) || $credentials[$field] === '') {
                throw new RuntimeException('Missing Office Reverb credentials.');
            }
        }

        return [$credentials['app_id'], $credentials['key'], $credentials['secret']];
    }
}
