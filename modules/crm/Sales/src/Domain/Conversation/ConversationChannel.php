<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Conversation;

use DateInterval;
use DateTimeImmutable;

enum ConversationChannel: string
{
    case Email = 'email';
    case Chat = 'chat';
    case Messenger = 'messenger';
    case Form = 'form';
    case Call = 'call';
    case Sms = 'sms';

    public function canReopen(DateTimeImmutable $closedAt, DateTimeImmutable $receivedAt): bool
    {
        $hours = match ($this) {
            self::Email => 168,
            self::Chat, self::Messenger => 24,
            self::Form, self::Call, self::Sms => 0,
        };

        return $hours > 0 && $closedAt <= $receivedAt
            && $receivedAt <= $closedAt->add(new DateInterval('PT'.$hours.'H'));
    }
}
