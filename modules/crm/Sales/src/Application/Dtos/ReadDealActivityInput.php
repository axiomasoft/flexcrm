<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;

final readonly class ReadDealActivityInput
{
    /** @param list<string> $includeRelated */
    public function __construct(
        public TimelineTarget $target,
        public ?TimelineCursor $cursor = null,
        public array $includeRelated = [],
        public ?bool $actionable = null,
        public ?string $source = null,
        public int $limit = 50,
    ) {}

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $target = new TimelineTarget(
            (string) $query['entity_type'],
            strtolower((string) $query['entity_id']),
            false,
        );
        $cursor = isset($query['after_id'], $query['after_at'])
            ? new TimelineCursor(strtolower((string) $query['after_id']), new DateTimeImmutable((string) $query['after_at']))
            : null;
        $includeRaw = str_replace('contacts', 'contact', (string) ($query['include_related'] ?? ''));
        $include = $includeRaw === '' ? [] : array_values(array_unique(explode(',', $includeRaw)));

        $actionable = null;
        if (array_key_exists('actionable', $query) && $query['actionable'] !== null && $query['actionable'] !== '') {
            $raw = $query['actionable'];
            if (is_bool($raw)) {
                $actionable = $raw;
            } elseif (in_array(strtolower((string) $raw), ['1', 'true'], true)) {
                $actionable = true;
            } elseif (in_array(strtolower((string) $raw), ['0', 'false'], true)) {
                $actionable = false;
            }
        }

        $source = isset($query['source']) && is_string($query['source']) && $query['source'] !== ''
            ? strtolower($query['source'])
            : null;

        $limit = isset($query['limit']) ? max(1, min(100, (int) $query['limit'])) : 50;

        return new self($target, $cursor, $include, $actionable, $source, $limit);
    }
}
