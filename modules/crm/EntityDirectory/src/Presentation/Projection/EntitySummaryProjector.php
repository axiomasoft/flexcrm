<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Presentation\Projection;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntitySummaryCardDto;
use FlexCrm\Modules\EntityDirectory\Application\Dto\EntitySummaryResultDto;
use FlexCrm\Modules\EntityDirectory\Application\Dto\RedactedEntityBadgeDto;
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
     * @param list<array{ref: EntityRef, visible: bool, summary: ?EntitySummaryItem}> $items
     */
    #[\NoDiscard]
    public function projectBatch(array $items): GetSummaryBatchOutput
    {
        $results = [];
        foreach ($items as $item) {
            $results[] = $this->projectItemDto($item['ref'], $item['visible'], $item['summary']);
        }

        return new GetSummaryBatchOutput($results);
    }

    /**
     * @return array{results: list<array{type: string, id: string, kind: string, visible: bool, summary: ?array<string, string|int|bool|null>}>}
     */
    #[\NoDiscard]
    public function project(GetSummaryBatchOutput $output): array
    {
        return $output->toArray();
    }

    #[\NoDiscard]
    public function projectItemDto(EntityRef $ref, bool $visible, ?EntitySummaryItem $summary): EntitySummaryResultDto
    {
        if (! $visible || $summary === null || ! $summary->ref->equals($ref)) {
            return new EntitySummaryResultDto(
                type: $ref->type->value,
                id: $ref->id->value,
                kind: self::KIND_HIDDEN,
                visible: false,
                summary: null,
            );
        }
        if ($summary->redactedBadge) {
            return new EntitySummaryResultDto(
                type: $ref->type->value,
                id: $ref->id->value,
                kind: self::KIND_REDACTED_BADGE,
                visible: true,
                summary: new RedactedEntityBadgeDto(
                    title: $summary->title,
                    acl_version: $summary->aclVersion,
                    redacted: true,
                ),
            );
        }

        return new EntitySummaryResultDto(
            type: $ref->type->value,
            id: $ref->id->value,
            kind: self::KIND_SUMMARY,
            visible: true,
            summary: new EntitySummaryCardDto(
                title: $summary->title,
                subtitle: $summary->subtitle,
                status_badge: $summary->statusBadge,
                updated_at: $summary->updatedAtIso,
                acl_version: $summary->aclVersion,
                redacted: false,
            ),
        );
    }

    /**
     * @return array{type: string, id: string, kind: string, visible: bool, summary: ?array<string, string|int|bool|null>}
     */
    #[\NoDiscard]
    public function projectItem(EntityRef $ref, bool $visible, ?EntitySummaryItem $summary): array
    {
        return $this->projectItemDto($ref, $visible, $summary)->toArray();
    }
}
