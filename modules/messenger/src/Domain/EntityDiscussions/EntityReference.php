<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

final readonly class EntityReference
{
    public const array TYPES = ['task', 'deal', 'request', 'lead', 'company', 'contact', 'document', 'post', 'ticket', 'vertical_record'];

    public function __construct(public string $type, public string $id)
    {
        if (!in_array($type, self::TYPES, true) || !self::isUuid($id)) {
            throw new MessengerProblem(422, 'validation_failed');
        }
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
    }

    public function key(): string
    {
        return $this->type.':'.$this->id;
    }
}
