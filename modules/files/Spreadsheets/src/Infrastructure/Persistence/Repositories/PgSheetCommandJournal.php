<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandJournal;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Support\StrongEtag;
use Vaulter\Sheets\Support\WorkbookClock;

final class PgSheetCommandJournal implements SheetCommandJournal
{
    public function find(
        SheetLockedMutation $mutation,
        SheetScope $scope,
        SheetTarget $target,
        string $document,
        string $command,
    ): ?stdClass {
        $db = VaulterSheetLockedMutation::connection($mutation);

        return $this->records($db)->where($this->identity($scope, $target, $document, $command))->lockForUpdate()->first();
    }

    /** @return array{string, string} */
    public function claim(
        SheetLockedMutation $mutation,
        SheetScope $scope,
        SheetTarget $target,
        SheetCommandState $state,
        SheetCommandInput $input,
        ?stdClass $previous,
    ): array {
        $db = VaulterSheetLockedMutation::connection($mutation);
        $id = $previous?->id ?? (string) Str::uuid7();
        $token = (string) Str::uuid7();
        $values = [
            'fingerprint' => $input->inputHash,
            'generation' => $state->marker->generation,
            'base_position' => $state->marker->position,
            'state' => 'running',
            // Host recovery requires a fresh authenticated actor and the same permission vector.
            'intent' => json_encode(['input_hash' => $input->inputHash, 'pv' => $input->permissions], JSON_THROW_ON_ERROR),
            'worker_token' => $token,
            'lease_until' => WorkbookClock::deadlineTimestamp($db, 'lease_seconds'),
            'replay_until' => WorkbookClock::deadlineTimestamp($db, 'replay_seconds'),
            'finished_at' => null,
            'error_code' => null,
        ];
        if ($previous === null) {
            $this->records($db)->insert($values + ['id' => $id] + $this->identity($scope, $target, $state->documentId, $input->command->id));
        } else {
            $this->records($db)->where('id', $id)->update($values);
        }

        return [$id, $token];
    }

    public function outcome(SheetLockedMutation $mutation, stdClass $row, SheetCommandInput $input): ?array
    {
        $db = VaulterSheetLockedMutation::connection($mutation);
        $confirmation = $input->detachFormatting && $row->state === 'rejected'
            && $row->error_code === SpreadsheetsProblems::CONFIRM_FORMULA_SHIFT && hash_equals($row->fingerprint, $input->confirmationHash);
        if (!hash_equals($row->fingerprint, $input->inputHash) && !$confirmation) {
            throw SpreadsheetsProblems::fromCode('idempotency_conflict', 409);
        }
        if (!WorkbookClock::future($db, $row->replay_until)) {
            throw SpreadsheetsProblems::fromCode('command_expired', 410);
        }
        if ($confirmation) {
            return null;
        }

        return match ($row->state) {
            'committed' => json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR),
            'rejected' => ['state' => 'rejected', 'error' => json_decode($row->intent, true, flags: JSON_THROW_ON_ERROR)['rejection']],
            'running' => WorkbookClock::future($db, $row->lease_until) ? ['state' => 'running', 'command_id' => $row->command_id] : null,
            default => throw SpreadsheetsProblems::fromCode('command_expired', 410),
        };
    }

    public function assertBase(SheetLockedMutation $mutation, SheetCommandState $state, SheetCommandInput $input): void
    {
        $db = VaulterSheetLockedMutation::connection($mutation);
        $command = $input->command;
        $marker = new WorkbookMarker($state->marker->generation, $state->marker->position, $state->marker->sha256);
        if ($command->generation !== $marker->generation) {
            throw SpreadsheetsProblems::fromCode('generation_changed', 409);
        }
        if ($command->policy === 'revalidate_by_id' || $command->ifMatch === $marker->etag($state->nodeId)) {
            return;
        }
        $position = StrongEtag::parsePosition($command->ifMatch, $state->nodeId, $state->marker->generation);
        if ($command->policy !== 'rebase_cells' || $position === null || $position >= $state->marker->position) {
            throw SpreadsheetsProblems::fromCode('version_conflict', 409);
        }
        $sheets = array_column($command->commands, 'sheet_id');
        $cursor = $position;
        $history = $this->records($db)->where('document_id', $state->documentId)->where('generation', $state->marker->generation)
            ->where('state', 'committed')->where('committed_position', '>', $position)->where('committed_position', '<=', $state->marker->position)
            ->orderBy('committed_position')->cursor();
        foreach ($history as $receipt) {
            $next = (int) $receipt->committed_position;
            $evidence = is_string($receipt->evidence) ? json_decode($receipt->evidence, true, flags: JSON_THROW_ON_ERROR) : null;
            $structural = $evidence['structural_sheets'] ?? null;
            if ($next > $cursor + 1 || !is_array($structural) || array_intersect($sheets, $structural) !== []) {
                throw SpreadsheetsProblems::fromCode('version_conflict', 409);
            }
            $cursor = $next;
        }
        if ($cursor !== $state->marker->position) {
            throw SpreadsheetsProblems::fromCode('version_conflict', 409);
        }
    }

    public function assertLease(SheetLockedMutation $mutation, string $id, string $token): void
    {
        $db = VaulterSheetLockedMutation::connection($mutation);
        if ($this->leased($db, $id, $token)->lockForUpdate()->first(['id']) === null) {
            throw SpreadsheetsProblems::fromCode('lease_lost', 503);
        }
    }

    public function settle(SheetLockedMutation $mutation, string $id, string $token, array $outcome): void
    {
        $db = VaulterSheetLockedMutation::connection($mutation);
        if ($outcome['state'] === 'committed') {
            $values = [
                'committed_position' => $outcome['marker']->position,
                'receipt_id' => $outcome['receipt_id'],
                'evidence' => json_encode($outcome, JSON_THROW_ON_ERROR),
                'evidence_until' => WorkbookClock::deadlineTimestamp($db, 'evidence_seconds'),
            ];
        } else {
            $row = $this->leased($db, $id, $token)->lockForUpdate()->first(['intent']);
            if ($row === null) {
                throw SpreadsheetsProblems::fromCode('lease_lost', 503);
            }
            $intent = is_string($row->intent ?? null)
                ? (json_decode($row->intent, true, flags: JSON_THROW_ON_ERROR) ?: [])
                : [];
            $intent['rejection'] = $outcome['error'];
            $values = [
                'error_code' => $outcome['error']['code'],
                'intent' => json_encode($intent, JSON_THROW_ON_ERROR),
            ];
        }
        $updated = $this->leased($db, $id, $token)->update($values + [
            'state' => $outcome['state'],
            'worker_token' => null,
            'lease_until' => null,
            'finished_at' => WorkbookClock::nowExpr($db),
        ]);
        if ($updated !== 1) {
            throw SpreadsheetsProblems::fromCode('lease_lost', 503);
        }
    }

    private function leased(Connection $db, string $id, string $token): Builder
    {
        return $this->records($db)->where('id', $id)->where('state', 'running')->where('worker_token', $token)
            ->where('lease_until', '>', WorkbookClock::nowExpr($db));
    }

    private function records(Connection $db): Builder
    {
        return $db->table('files.v_sheets_commands')->useWritePdo();
    }

    /** @return array<string, string> */
    private function identity(SheetScope $scope, SheetTarget $target, string $document, string $command): array
    {
        return [
            'tenant_id' => $scope->tenantId(),
            'subject_type' => $target->actorType(),
            'subject_id' => $scope->actorId(),
            'project_scope' => 'drive:'.$target->driveId(),
            'document_id' => $document,
            'command_id' => $command,
        ];
    }
}
