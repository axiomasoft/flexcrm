<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Broadcasting;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Domain\{RealtimePrincipal, RealtimeUserKey};

/**
 * Authorizes Reverb/Pusher `pusher:signin` and private/presence channel subscriptions
 * with HMAC-SHA256 signatures from mounted secret `/run/secrets/messenger/reverb_app_secret`.
 */
final readonly class ChannelAuthorizationService
{
    public const string DEFAULT_SECRET_PATH = '/run/secrets/messenger/reverb_app_secret';

    public function __construct(
        private RealtimeChannelNames $names,
        private ?string $appKey = null,
        private ?string $secretPath = null,
    ) {}

    /** @return array{auth: string, user_data: string} */
    public function authorizeUserSignin(RealtimePrincipal $principal, string $socketId, int $sessionEpoch = 0): array
    {
        if (!RealtimeUserKey::validSocket($socketId)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.realtime_signin_denied', 'Invalid socket identifier.');
        }

        $accountId = $principal->scope->accountId;
        $actorId = (string) $principal->scope->actorId;
        $userData = json_encode([
            'id' => "{$accountId}:{$actorId}",
            'account_id' => $accountId,
            'actor_id' => $actorId,
            'session_epoch' => $sessionEpoch,
            'expires_at' => time() + 30,
        ], JSON_THROW_ON_ERROR);

        [$key, $secret] = $this->credentials();
        $signature = hash_hmac('sha256', "{$socketId}::user::{$userData}", $secret);

        return [
            'auth' => "{$key}:{$signature}",
            'user_data' => $userData,
        ];
    }

    /**
     * @return array{auth: string, channel_data?: string}
     */
    public function authorizeChannel(
        RealtimePrincipal $principal,
        string $socketId,
        string $channelName,
        bool $isMember,
        ?int $liveAclVersion = null,
    ): array {
        if (!RealtimeUserKey::validSocket($socketId) || !$isMember) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.realtime_channel_denied', 'Realtime channel access denied.');
        }

        $parsed = strlen($channelName) <= 164 ? $this->names->parse($channelName) : null;
        if ($parsed === null || $parsed['account'] !== $principal->accountHex) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.realtime_channel_denied', 'Realtime channel access denied.');
        }

        if ($liveAclVersion !== null && ($parsed['version'] ?? null) !== $liveAclVersion) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.realtime_channel_denied', 'Realtime channel ACL version mismatch.');
        }

        [$key, $secret] = $this->credentials();
        $isPresence = ($parsed['presence'] ?? false) === true;
        if ($isPresence) {
            $channelData = json_encode([
                'user_id' => (string) $principal->scope->actorId,
                'user_info' => ['account_id' => $principal->scope->accountId],
            ], JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256', "{$socketId}:{$channelName}:{$channelData}", $secret);

            return ['auth' => "{$key}:{$signature}", 'channel_data' => $channelData];
        }

        $signature = hash_hmac('sha256', "{$socketId}:{$channelName}", $secret);

        return ['auth' => "{$key}:{$signature}"];
    }

    /** @return array{string, string} */
    private function credentials(): array
    {
        $path = $this->secretPath ?: ((string) (getenv('MESSENGER_REVERB_APP_SECRET_FILE') ?: self::DEFAULT_SECRET_PATH));
        $secret = is_file($path) ? trim((string) file_get_contents($path)) : '';
        if ($secret === '') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.realtime_auth_unavailable', 'Reverb app secret is unavailable.');
        }
        $key = $this->appKey ?: ((string) (getenv('MESSENGER_REVERB_APP_KEY') ?: 'reverb'));

        return [$key, $secret];
    }
}
