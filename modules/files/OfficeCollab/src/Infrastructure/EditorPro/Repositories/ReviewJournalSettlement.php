<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Outbox\SuggestionDecisionBridge;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;
use Vaulter\Collaboration\CollaborationCall;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\ReviewManager;

final readonly class ReviewJournalSettlement
{
    public function __construct(
        private DatabaseManager $database,
        private TenantSqlGuard $guard,
        private HostUserResolver $users,
        private Vaulter $vaulter,
        private ReviewManager $review,
        private SuggestionRepository $suggestions,
        private SuggestionDecisionBridge $bridge,
    ) {}

    /** @param array{id: string, command_id: string, fingerprint: string, generation: int, state: string, receipt_id: ?string, rejection_code: ?string} $result */
    public function settle(CollaborationCall $call, array $result): void
    {
        $db = $this->database->connection('pgsql');
        $scope = $this->guard->context($db);
        if ($scope->scopeId !== $call->tenant || $scope->actorId !== $call->principal->id) {
            throw new LogicException('Journal settlement must use the admitted room scope.');
        }

        $node = $call->ref->nodeId;
        $document = $db->table('files.v_documents')->where('tenant_id', $scope->scopeId)->where('node_id', $node)->value('id');
        if ($document === null) {
            return;
        }

        $rows = $this->suggestions->forDocument($db, $document, $result['generation'])
            ->where('tenant_id', $scope->scopeId)->whereNotNull('bridge_context');
        $pending = (clone $rows)->where('state', 'open')
            ->whereRaw("provenance_json #>> '{pending_journal,command_row_id}' = ?", [$result['id']])
            ->whereRaw("provenance_json #>> '{pending_journal,fingerprint}' = ?", [$result['fingerprint']]);

        if ($result['state'] === 'rejected') {
            // A failed journal command leaves the suggestion open for a fresh decision.
            foreach ($this->suggestions->readProvenances($pending->lockForUpdate()) as $id => $provenance) {
                unset($provenance['pending_journal']);
                $provenance['last_journal_rejection'] = $result['rejection_code'] ?? 'journal_rejected';
                (clone $pending)->where('id', $id)->increment('version', 1, [
                    'provenance_json' => SuggestionRepository::encodeProvenance($provenance),
                    'bridge_context' => null,
                    'updated_at' => now(),
                ]);
            }

            return;
        }

        if ($result['state'] !== 'committed' || $result['receipt_id'] === null) {
            return;
        }

        foreach ($this->suggestions->readProvenances($pending) as $id => $provenance) {
            $intent = $provenance['pending_journal'];
            $drive = $this->vaulter->findDriveById($call->ref->driveId);
            $actor = $this->users->find($call->principal);
            if ($drive === null || $actor === null) {
                throw new LogicException('A committed review command requires its admitted drive and actor.');
            }

            // Replay the original decision so Vaulter projects the durable receipt and rebases other suggestions.
            $operations = $this->review->suggestions($drive->actingAs($actor));
            $decision = $intent['decision'] === 'accepted'
                ? $operations->accept($node, $id, $result['generation'], $intent['versions'][$id], $result['command_id'])
                : $operations->reject($node, $id, $result['generation'], $intent['versions'][$id], $result['command_id']);
            if ($decision->state !== $intent['decision']) {
                throw new LogicException('Review decision did not settle with its journal command.');
            }
        }

        // The persisted receipt also identifies decisions projected before this hook was installed.
        $receipt = $result['receipt_id'];
        $unpublished = $rows->whereIn('state', ['accepted', 'rejected'])->where('bridge_published', false)
            ->where(static fn (Builder $query) => $query->where('receipt_id', $receipt)
                ->orWhereRaw("provenance_json ->> 'journal_receipt_id' = ?", [$receipt]))->pluck('id');
        foreach ($unpublished as $id) {
            $this->bridge->publish($db, $scope, $node, $document, $id);
        }
    }
}
