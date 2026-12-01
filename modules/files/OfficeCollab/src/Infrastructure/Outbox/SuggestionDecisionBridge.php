<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Outbox;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Application\Bridge\Services\PublishReviewBridge;
use Illuminate\Database\Connection;

final readonly class SuggestionDecisionBridge
{
    public function __construct(private PublishReviewBridge $bridge) {}

    public function publish(Connection $db, ScopeContext $scope, string $node, string $document, string $id): void
    {
        $query = $db->table('files.v_document_suggestions')->where('tenant_id', $scope->scopeId)
            ->where('document_id', $document)->where('id', $id)->whereIn('state', ['accepted', 'rejected'])
            ->whereNotNull('bridge_context')->where('bridge_published', false);
        $entry = (clone $query)->lockForUpdate()->first(['bridge_context', 'payload', 'version']);
        if ($entry === null) {
            return;
        }

        $origin = json_decode($entry->bridge_context, true, flags: JSON_THROW_ON_ERROR);
        $payload = json_decode($entry->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->bridge->execute($scope, $origin, PublishReviewBridge::SUGGESTION_DECIDED, $node,
            $id, json_encode([$payload['before'] ?? '', $payload['after'] ?? ''], JSON_THROW_ON_ERROR), (int) $entry->version);
        $query->update(['bridge_published' => true]);
    }
}
