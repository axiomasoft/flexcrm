<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProxymaEgress;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter;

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
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid Telegram relay payload.');
            }
            if (!$this->telegram->allow($message['connector_account_id'], $message['chat_id'], $message['is_group'])) {
                throw new DomainProblem(ProblemCategory::RateLimited, 'messenger.telegram_rate_limited', 'Telegram rate limit exceeded.');
            }
        }
        $this->proxyma->send($operationId, $message);
    }
}
