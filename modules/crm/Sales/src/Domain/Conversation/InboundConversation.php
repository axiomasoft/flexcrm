<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Conversation;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class InboundConversation
{
    public function __construct(
        public ConversationChannel $channel,
        public string $threadKey,
        public DateTimeImmutable $receivedAt,
        public ?string $externalChannel = null,
        public ?string $chatomChannelId = null,
        public ?string $identityType = null,
        public ?string $normalizedIdentity = null,
    ) {
        if (trim($threadKey) === '' || mb_strlen($threadKey) > 255
            || (($identityType === null) !== ($normalizedIdentity === null))
            || ($identityType !== null && !in_array($identityType, ['email', 'phone'], true))) {
            throw SalesProblems::invalidInput();
        }
    }
}
