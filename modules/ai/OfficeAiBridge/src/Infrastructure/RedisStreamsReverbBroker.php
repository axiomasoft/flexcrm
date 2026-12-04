<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use Throwable;

/**
 * Account-isolated Office AI realtime broker using Redis Streams (`XADD` wakeup) + Laravel Reverb (`:8081`)
 * with `pusher:signin` `{accountId}` channel isolation and Redis Lua 3-phase circuit breaker (`CF-13`, `ADR-N29`).
 */
final readonly class RedisStreamsReverbBroker implements RealtimeBroker
{
    public const string DEFAULT_REVERB_ORIGIN = 'http://reverb:8081';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string SOCKET_ID_PATTERN = '/\A[0-9]{1,20}\.[0-9]{1,20}\z/';

    /**
     * @param Closure(string, string, array<string, mixed>): string $streamAppender
     *        Appends `(string $streamKey, string $eventType, array $frame): string` via Redis `XADD` and returns stream ID.
     * @param Closure(string, string, int): list<array{cursor: string, event_type: string, payload: array<string, mixed>}> $streamReader
     *        Reads `(string $streamKey, string $afterCursor, int $limit)` from Redis Stream (`XREAD`/`XRANGE`).
     * @param Closure(string, string, string): void $reverbEventDispatcher
     *        Sends signed HTTP POST `(string $url, string $channel, string $bodyJson)` to Laravel Reverb `:8081`.
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(): int $clockSeconds
     */
    public function __construct(
        private RedisLuaThreePhaseCircuitBreaker $circuitBreaker,
        private Closure $streamAppender,
        private Closure $streamReader,
        private Closure $reverbEventDispatcher,
        private Closure $transactionLevelProbe,
        private Closure $clockSeconds,
        private string $reverbOrigin = self::DEFAULT_REVERB_ORIGIN,
        private string $reverbAppId = 'flexcrm-ai',
        private string $reverbKey = 'flexcrm-reverb-key',
        #[\SensitiveParameter] private string $reverbSecret = 'flexcrm-reverb-secret',
    ) {
        if (preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $reverbOrigin) !== 1
            || $reverbAppId === '' || $reverbKey === '' || $reverbSecret === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_reverb_config',
                detail: 'Valid Reverb origin (:8081) and credentials are required.',
                httpStatusOverride: 422,
            );
        }
    }

    #[\NoDiscard]
    public static function channelName(string $accountId, string $sessionId): string
    {
        if (preg_match(self::UUID_PATTERN, $accountId) !== 1 || preg_match(self::UUID_PATTERN, $sessionId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_stream_scope',
                detail: 'Valid accountId and sessionId UUIDs are required for Reverb channel isolation.',
                httpStatusOverride: 422,
            );
        }

        $accountHex = strtolower(str_replace('-', '', $accountId));

        return 'private-acc.'.$accountHex.'.ai.session.'.strtolower($sessionId);
    }

    #[\NoDiscard]
    public static function streamKey(string $accountId, string $sessionId): string
    {
        if (preg_match(self::UUID_PATTERN, $accountId) !== 1 || preg_match(self::UUID_PATTERN, $sessionId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_stream_scope',
                detail: 'Valid accountId and sessionId UUIDs are required for Redis Stream key.',
                httpStatusOverride: 422,
            );
        }

        $accountHex = strtolower(str_replace('-', '', $accountId));

        return 'ai:office:stream:'.$accountHex.':'.strtolower($sessionId);
    }

    public function publish(
        string $accountId,
        string $sessionId,
        string $eventType,
        array $payload,
        ?string $cursorId = null,
    ): array {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.transaction_active_during_stream_io',
                detail: sprintf('S04 violation: Reverb/Redis publish requires Tx0 (transactionLevel=%d).', $txLevel),
                retryable: true,
                httpStatusOverride: 503,
            );
        }

        $channel = self::channelName($accountId, $sessionId);
        $streamKey = self::streamKey($accountId, $sessionId);
        $circuitKey = 'reverb:'.strtolower($accountId);

        $frame = [
            'account_id' => strtolower($accountId),
            'session_id' => strtolower($sessionId),
            'event_type' => $eventType,
            'cursor_id' => $cursorId,
            'payload' => $payload,
        ];

        // Durable Redis Streams XADD wakeup precedes Reverb push
        $streamId = ($this->streamAppender)($streamKey, $eventType, $frame);

        $_ = $this->circuitBreaker->allowRequest($circuitKey);

        $path = '/apps/'.rawurlencode($this->reverbAppId).'/events';
        $dataJson = json_encode($frame + ['stream_id' => $streamId], JSON_THROW_ON_ERROR);
        $body = json_encode([
            'name' => 'ai.office.event',
            'channels' => [$channel],
            'data' => $dataJson,
        ], JSON_THROW_ON_ERROR);

        $query = http_build_query([
            'auth_key' => $this->reverbKey,
            'auth_timestamp' => ($this->clockSeconds)(),
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ], encoding_type: PHP_QUERY_RFC3986);
        $signature = hash_hmac('sha256', "POST\n".$path."\n".$query, $this->reverbSecret);
        $url = $this->reverbOrigin.$path.'?'.$query.'&auth_signature='.$signature;

        try {
            ($this->reverbEventDispatcher)($url, $channel, $body);
            $_ = $this->circuitBreaker->recordSuccess($circuitKey);

            return [
                'stream_id' => $streamId,
                'channel' => $channel,
                'published' => true,
            ];
        } catch (Throwable $e) {
            $_ = $this->circuitBreaker->recordFailure($circuitKey);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.reverb_publish_failed',
                detail: 'Reverb :8081 delivery failed after durable Redis Stream XADD.',
                retryable: true,
                httpStatusOverride: 503,
                previous: $e,
            );
        }
    }

    public function readSinceCursor(string $accountId, string $sessionId, string $afterCursor = '0-0', int $limit = 100): array
    {
        $streamKey = self::streamKey($accountId, $sessionId);
        $boundedLimit = max(1, min(500, $limit));

        return ($this->streamReader)($streamKey, $afterCursor, $boundedLimit);
    }

    public function authorizeChannel(string $accountId, string $sessionId, string $socketId): array
    {
        if (preg_match(self::SOCKET_ID_PATTERN, $socketId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_socket_id',
                detail: 'Valid Pusher/Reverb socket_id is required.',
                httpStatusOverride: 422,
            );
        }

        $channel = self::channelName($accountId, $sessionId);
        $channelAuth = $this->reverbKey.':'.hash_hmac('sha256', $socketId.':'.$channel, $this->reverbSecret);

        $normalizedAccount = strtolower($accountId);
        $userData = json_encode(['id' => $normalizedAccount, 'account_id' => $normalizedAccount], JSON_THROW_ON_ERROR);
        $userAuth = $this->reverbKey.':'.hash_hmac('sha256', $socketId.'::user::'.$userData, $this->reverbSecret);

        return [
            'channel' => $channel,
            'auth' => $channelAuth,
            'user_data' => $userData,
            'user_auth' => $userAuth,
        ];
    }
}
