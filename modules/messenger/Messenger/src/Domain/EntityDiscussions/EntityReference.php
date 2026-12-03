<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

final readonly class EntityReference
{
    public const array TYPES = ['task', 'deal', 'request', 'lead', 'company', 'contact', 'document', 'post', 'ticket', 'vertical_record'];

    /** Discussion entity type -> canonical EntityAuthority `<domain>.<entity>` key (ADR-N11). */
    public const array ENTITY_TYPE_KEYS = [
        'task' => 'tasks.task',
        'deal' => 'sales.deal',
        'request' => 'sales.request',
        'lead' => 'sales.lead',
        'company' => 'sales.company',
        'contact' => 'sales.contact',
        'document' => 'files.document',
        'post' => 'feed.post',
        'ticket' => 'sales.ticket',
        'vertical_record' => 'vert.record',
    ];

    public function __construct(public string $type, public string $id)
    {
        if (!in_array($type, self::TYPES, true) || !self::isUuid($id)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid entity reference.');
        }
    }

    /** Maps a canonical `<domain>.<entity>` key back to a discussion reference; null for non-discussable types. */
    public static function fromEntityTypeKey(string $typeKey, string $id): ?self
    {
        $type = array_search($typeKey, self::ENTITY_TYPE_KEYS, true);

        return is_string($type) && self::isUuid($id) ? new self($type, $id) : null;
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
    }

    public function key(): string
    {
        return $this->type.':'.$this->id;
    }

    /** Canonical EntityAuthority type key of this discussion reference. */
    public function entityTypeKey(): string
    {
        return self::ENTITY_TYPE_KEYS[$this->type];
    }

    /** @return array{type: string, id: string} */
    public function authorityRef(): array
    {
        return ['type' => $this->entityTypeKey(), 'id' => $this->id];
    }
}
