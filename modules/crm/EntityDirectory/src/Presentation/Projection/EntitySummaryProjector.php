<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Presentation\Projection;

use FlexCrm\Modules\EntityDirectory\Application\Queries\GetSummaryBatchOutput;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;

/**
 * Projects `entities.get_summary_batch` results into the signed Wire response body.
 *
 * Three mutually exclusive shapes per item (always echoing the requested `type` / `id`):
 * - `entity_summary`: full FLS-projected card (`title`, `subtitle`, `status_badge`, `updated_at`, `acl_version`);
 * - `redacted_entity_badge` (RedactedEntityBadge): `plan:base` actor without the paid vertical slot sees only the
 *   type title, no protected commercial fields, never a 403;
 * - `hidden`: anti-oracle placeholder identical for "no access" and "not found".
 */
final readonly class EntitySummaryProjector
{
    public const string KIND_SUMMARY = 'entity_summary';

    public const string KIND_REDACTED_BADGE = 'redacted_entity_badge';

    public const string KIND_HIDDEN = 'hidden';

    /**
     * @return array{results: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function project(GetSummaryBatchOutput $output): array
    {
        $results = [];
        foreach ($output->items as $item) {
            $results[] = $this->projectItem($item['ref'], $item['visible'], $item['summary']);
        }

        return ['results' => $results];
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function projectItem(EntityRef $ref, bool $visible, ?EntitySummaryItem $summary): array
    {
        $base = ['type' => $ref->type->value, 'id' => $ref->id->value];
        if (! $visible || $summary === null || ! $summary->ref->equals($ref)) {
            return $base + ['kind' => self::KIND_HIDDEN, 'visible' => false, 'summary' => null];
        }
        if ($summary->redactedBadge) {
            return $base + [
                'kind' => self::KIND_REDACTED_BADGE,
                'visible' => true,
                'summary' => [
                    'title' => $summary->title,
                    'acl_version' => $summary->aclVersion,
                    'redacted' => true,
                ],
            ];
        }

        return $base + [
            'kind' => self::KIND_SUMMARY,
            'visible' => true,
            'summary' => [
                'title' => $summary->title,
                'subtitle' => $summary->subtitle,
                'status_badge' => $summary->statusBadge,
                'updated_at' => $summary->updatedAtIso,
                'acl_version' => $summary->aclVersion,
                'redacted' => false,
            ],
        ];
    }
}
