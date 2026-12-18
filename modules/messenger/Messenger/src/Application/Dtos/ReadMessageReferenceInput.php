<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dtos;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;

final readonly class ReadMessageReferenceInput
{
    public function __construct(
        public string $space,
        public string $channelId,
        public string $messageId,
    ) {
        if (!in_array($space, ['messenger', 'entity_discussions'], true)
            || !EntityReference::isUuid($channelId) || !EntityReference::isUuid($messageId)) {
            throw self::invalid();
        }
    }

    public static function fromWire(object $payload): self
    {
        if (count((array) $payload) !== 4 || ($payload->kind ?? null) !== 'message'
            || !is_string($payload->space ?? null) || !is_string($payload->channelId ?? null)
            || !is_string($payload->messageId ?? null)) {
            throw self::invalid();
        }

        return new self($payload->space, $payload->channelId, $payload->messageId);
    }

    public function source(): array
    {
        return ['kind' => 'message', 'space' => $this->space, 'channelId' => $this->channelId, 'messageId' => $this->messageId];
    }

    private static function invalid(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_reference', 'Invalid message reference.');
    }
}
