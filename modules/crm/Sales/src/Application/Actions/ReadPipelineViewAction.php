<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Sales\Application\Dtos\ReadPipelineViewInput;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\ReadPipelineViewRepository;

final readonly class ReadPipelineViewAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private ReadPipelineViewRepository $repository,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function execute(ReadPipelineViewInput $input): array
    {
        $readableFields = SalesRecordFields::readable(SalesEntity::Deal);
        $auth = $this->access->prepare('crm.deal.view', $readableFields, collection: true);

        // FLS Anti-Oracle: reject any filter or sort referencing a Hidden or Masked field BEFORE any SQL executes.
        foreach ($input->filteredFields() as $field) {
            $mode = $auth->fields->mode($field);
            if ($mode === FieldPolicyMode::Hidden || $mode === FieldPolicyMode::Masked) {
                throw SalesProblems::fromCode(
                    'fls_filter_forbidden',
                    403,
                    sprintf('Filtering or sorting by restricted field "%s" is forbidden.', $field),
                );
            }
        }

        // Probe screen capabilities at transaction level 0 (outside DB transaction, S04).
        $canManagePipeline = $this->hasCapability('crm.pipeline.manage');
        $canMoveStage = $this->hasCapability('crm.deal.move_stage');
        $canCreateDeal = $this->hasCapability('crm.deal.create');
        $canEditDeal = $this->hasCapability('crm.deal.edit');
        $canReopenDeal = $this->hasCapability('crm.deal.reopen');

        [$rows, $hasMore, $stages] = $this->access->execute(
            $auth,
            function () use ($input): array {
                $page = $this->repository->page($input);
                $stageList = $this->repository->stages($input->pipelineId);

                return [$page['rows'], $page['has_more'], $stageList];
            },
        );

        $nextCursor = ($hasMore && $rows !== []) ? (string) $rows[count($rows) - 1]['id'] : null;

        $pending = [];
        foreach ($rows as $row) {
            $facts = StageTransitioner::facts($row);
            try {
                $rowAuth = $this->access->prepare('crm.deal.view', $readableFields, resource: $facts);
            } catch (WireError|DomainProblem $error) {
                if (self::hidden($error)) {
                    continue;
                }
                throw $error;
            }

            $pending[] = [$row, $facts, $rowAuth];
        }

        $visible = [];
        $stageCounts = [];
        $stageTotals = [];
        $amountMode = $auth->fields->mode('amount_minor');
        $amountAllowedAtCollection = !in_array($amountMode, [FieldPolicyMode::Hidden, FieldPolicyMode::Masked], true);
        $anyAmountRedacted = !$amountAllowedAtCollection;

        if ($pending !== []) {
            $ids = array_map(static fn (array $item): string => (string) $item[0]['id'], $pending);
            $fresh = $this->access->execute($auth, fn (): array => $this->repository->findVisibleByIds($ids));

            foreach ($pending as [$snapshot, $facts, $rowAuth]) {
                try {
                    $record = $this->access->execute($rowAuth, function () use ($fresh, $snapshot, $facts): array {
                        $current = $fresh[(string) $snapshot['id']]
                            ?? throw SalesProblems::fromCode('resource_not_found', 404, 'The CRM deal is unavailable.');
                        if (StageTransitioner::facts($current) !== $facts) {
                            throw SalesProblems::fromCode('authorization_changed', 409, 'The CRM deal changed. Refresh and retry.');
                        }

                        return $current;
                    });
                } catch (WireError|DomainProblem $error) {
                    if (self::hidden($error)) {
                        continue;
                    }
                    throw $error;
                }

                $projected = $this->fields->projectRead(
                    $rowAuth->fields,
                    SalesRecordFields::project(SalesEntity::Deal, $record),
                );
                $visible[] = $projected;

                $stageId = (string) $record['stage_id'];
                $stageCounts[$stageId] = ($stageCounts[$stageId] ?? 0) + 1;

                $rowAmountMode = $rowAuth->fields->mode('amount_minor');
                if ($amountAllowedAtCollection && !in_array($rowAmountMode, [FieldPolicyMode::Hidden, FieldPolicyMode::Masked], true) && array_key_exists('amount_minor', $projected) && is_numeric($projected['amount_minor'])) {
                    $stageTotals[$stageId] = ($stageTotals[$stageId] ?? 0) + (int) $projected['amount_minor'];
                } else {
                    $anyAmountRedacted = true;
                }
            }
        }

        $stageSummaries = array_map(
            static function (array $stage) use ($stageCounts, $stageTotals, $anyAmountRedacted): array {
                $id = (string) $stage['id'];
                $summary = $stage + [
                    'deal_count' => $stageCounts[$id] ?? 0,
                ];
                if (!$anyAmountRedacted) {
                    $summary['total_amount_minor'] = $stageTotals[$id] ?? 0;
                }

                return $summary;
            },
            $stages,
        );

        return [
            'data' => $visible,
            'meta' => [
                'pipeline_id' => $input->pipelineId,
                'next_cursor' => $nextCursor,
                'amount_redacted' => $anyAmountRedacted,
                'capabilities' => [
                    'can_manage_pipeline' => $canManagePipeline,
                    'can_move_stage' => $canMoveStage,
                    'can_create_deal' => $canCreateDeal,
                    'can_edit_deal' => $canEditDeal,
                    'can_reopen_deal' => $canReopenDeal,
                ],
                'stages' => $stageSummaries,
            ],
        ];
    }

    /** @param array<string, mixed>|null $resource */
    private function hasCapability(string $permission, ?array $resource = null): bool
    {
        try {
            $this->access->prepare($permission, [], resource: $resource, collection: $resource === null);

            return true;
        } catch (WireError|DomainProblem $error) {
            if (self::denied($error)) {
                return false;
            }

            throw $error;
        }
    }

    private static function hidden(WireError|DomainProblem $error): bool
    {
        $code = $error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode;

        return in_array($code, ['authorization_denied', 'resource_not_found'], true);
    }

    private static function denied(WireError|DomainProblem $error): bool
    {
        if ($error instanceof DomainProblem) {
            if (in_array($error->httpStatus(), [403, 404], true)) {
                return true;
            }
            $code = $error->legacyV1Code() ?? $error->errorCode;
        } else {
            if (in_array($error->status, [403, 404], true)) {
                return true;
            }
            $code = $error->errorCode;
        }

        return in_array($code, [
            'authorization_denied',
            'resource_not_found',
            'tariff_feature_disabled',
            'seat_frozen_over_quota',
        ], true);
    }
}
