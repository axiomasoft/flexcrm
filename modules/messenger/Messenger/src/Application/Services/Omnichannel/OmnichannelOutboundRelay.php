<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProxymaEgress;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

final readonly class OmnichannelOutboundRelay
{
    public function __construct(
        private ExternalMessageGuard $guard,
        private ProxymaEgress $proxyma,
        private ConnectionHygiene $hygiene,
        private TelegramRateLimiter $telegram,
    ) {}

    public function deliver(string $operationId, array $message): void
    {
        $this->hygiene->assertIdle();
        $this->guard->enforce($message['metadata'] ?? []);
        if (($message['provider'] ?? null) === 'telegram') {
            if (!is_string($message['connector_account_id'] ?? null) || !is_string($message['chat_id'] ?? null)
                || !is_bool($message['is_group'] ?? null)) {
                throw new MessengerProblem(422, 'validation_failed');
            }
            if (!$this->telegram->allow($message['connector_account_id'], $message['chat_id'], $message['is_group'])) {
                throw new MessengerProblem(429, 'telegram_rate_limited');
            }
        }
        $this->proxyma->send($operationId, $message);
    }
}
