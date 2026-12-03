<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Command\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Spreadsheets\Application\Command\Services\CalculateSheetCommandService;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandJournal;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetDocumentMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGenerator;
use stdClass;

final readonly class CommitSheetCommandAction
{
    public function __construct(
        private IdleTransaction $transactions,
        private TariffEntitlementRestriction $tariffs,
        private SheetPermissionFence $permissions,
        private SheetDocumentMutation $documents,
        private SheetCommandJournal $journal,
        private CalculateSheetCommandService $calculation,
        private UniqueIdGenerator $ids,
    ) {}

    /** @return array<string, mixed> */
    public function execute(SheetScope $scope, SheetTarget $target, SheetCommandInput $input): array
    {
        $this->transactions->assertIdle();
        $this->tariffs->requireFeature($scope->accountId());
        if ($scope->isSystem() || $scope->tenantId() !== $target->tenantId() || $scope->activeRoleId() === null
            || $scope->actorId() !== $target->actorId() || $target->actorType() !== 'org_user') {
            throw SpreadsheetsProblems::fromCode('forbidden', 403);
        }
        $claim = $this->documents->run($scope, $target, function (SheetLockedMutation $locked) use ($scope, $target, $input): array {
            $this->permissions->assertCurrent($scope, $target, $input->permissions);
            $state = $locked->snapshot();
            $previous = $this->journal->find($locked, $scope, $target, $state->documentId, $input->command->id);
            if ($previous !== null && ($outcome = $this->journal->outcome($locked, $previous, $input)) !== null) {
                return ['outcome' => $outcome];
            }
            if ($state->type !== SheetCommandState::DOCUMENT_TYPE || $state->writeMode !== 'snapshot'
                || $state->protocol !== null || $state->pending || !$state->isWorkbookContent) {
                throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
            }
            $this->journal->assertBase($locked, $state, $input);

            return ['state' => $state, 'lease' => $this->journal->claim($locked, $scope, $target, $state, $input, $previous)];
        });
        if (isset($claim['outcome'])) {
            return $claim['outcome'];
        }

        [$id, $lease] = $claim['lease'];
        $base = $claim['state'];
        $this->transactions->assertIdle();
        $problem = null;
        $calc = null;
        try {
            $calc = $this->calculation->apply($target, $base, $input, $id);
        } catch (DomainProblem $problem) {
            if ($problem->httpStatus() >= 500) {
                throw $problem;
            }
        }
        $this->tariffs->requireFeature($scope->accountId());

        return $this->documents->run($scope, $target, function (SheetLockedMutation $locked) use (
            $scope, $target, $input, $id, $lease, $base, $problem, $calc,
        ): array {
            $this->permissions->assertCurrent($scope, $target, $input->permissions);
            $current = $locked->snapshot();
            $this->journal->assertLease($locked, $id, $lease);
            if ($current->marker->generation !== $base->marker->generation
                || $current->marker->position !== $base->marker->position
                || $current->writeMode !== $base->writeMode
                || $current->protocol !== $base->protocol
                || $current->pending
                || !hash_equals($current->marker->sha256, $base->marker->sha256)) {
                throw SpreadsheetsProblems::fromCode('version_conflict', 409);
            }
            if ($problem === null && $calc !== null) {
                $next = $locked->replace($calc['content'], $base->marker->position);
                $outcome = [
                    'state' => 'committed',
                    'command_id' => $input->command->id,
                    'receipt_id' => $this->ids->uuid7(),
                    'marker' => $next,
                    'etag' => $next->etag($target->nodeId()),
                    'structural_sheets' => $this->structuralSheets($input),
                    'changed_ranges' => $calc['changed_ranges'],
                    'checks' => $calc['checks'] ?? new stdClass(),
                ];
            } else {
                $outcome = [
                    'state' => 'rejected',
                    'command_id' => $input->command->id,
                    'error' => [
                        'code' => $problem?->legacyV1Code() ?? $problem?->errorCode ?? 'runtime_failed',
                        'status' => $problem?->httpStatus() ?? 503,
                        'detail' => $problem?->context ?? [],
                    ],
                ];
            }
            $this->journal->settle($locked, $id, $lease, $outcome);

            return $outcome;
        });
    }

    /** @return list<string> */
    private function structuralSheets(SheetCommandInput $input): array
    {
        $ids = [];
        foreach ($input->command->commands as $command) {
            if (in_array($command->kind, [
                'insert_row_before', 'delete_row', 'insert_column_before', 'delete_column', 'add_sheet', 'rename_sheet', 'delete_sheet',
            ], true)) {
                $ids[] = $command->sheet_id;
            }
        }

        return array_values(array_unique($ids));
    }
}
