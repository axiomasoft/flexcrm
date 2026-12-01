<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use Illuminate\Support\Str;

final readonly class OfficeFilesHoldCheckAdapter
{
    public function __construct(private WireClient $wire) {}

    /** @param list<string> $entityIds */
    public function hasLegalHold(WireContext $context, array $entityIds): bool
    {
        if ($entityIds === [] || !array_is_list($entityIds) || count($entityIds) > 500
            || !array_all($entityIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))
            || count(array_unique($entityIds)) !== count($entityIds)) {
            throw new WireError('vertical_custody_unavailable', 503, 'Invalid Files custody batch.');
        }
        if ($context->audienceCell !== 'files' || config('verticals.files_wire_origin', '') === '') {
            throw new WireError('vertical_custody_unavailable', 503, 'Files custody is unavailable.');
        }
        $receipt = $this->wire->call(
            new WireOperation('files.legal_hold.evaluate_batch', 'POST', '/internal/v1/files/legal-holds/evaluate-batch', false),
            $context,
            (string) Str::uuid7(),
            null,
            json_encode(['drive_profile' => 'vertical_object', 'entity_ids' => $entityIds], JSON_THROW_ON_ERROR),
        );
        $result = $receipt->result;
        $held = $result->data->held_node_ids ?? null;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200
            || !is_array($held) || !array_is_list($held) || count($held) > 500
            || !array_all($held, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw new WireError('vertical_custody_unavailable', 503, 'Files custody could not be verified.');
        }

        return $held !== [];
    }
}
