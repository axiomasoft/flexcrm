<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Stage;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final class StageTransitionRules
{
    /** @param array<string, mixed> $from @param array<string, mixed> $to */
    public function checkTopology(array $from, array $to, bool $nextOpenStage): void
    {
        if ($from['pipeline_id'] !== $to['pipeline_id']) {
            throw SalesProblems::fromCode('stage_pipeline_mismatch', 409, 'The destination stage must belong to the record pipeline.');
        }
        $topology = match ($from['transition_mode']) {
            'free' => true,
            'sequential_forward' => $nextOpenStage || $to['semantics'] !== 'open' || $from['semantics'] !== 'open',
            'strict_graph' => in_array($to['id'], $from['allowed_next_stage_ids'], true),
            default => false,
        };
        if (!$topology) {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'The pipeline does not permit this stage move.');
        }
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $stage */
    public function checkRequiredFields(array $record, array $stage): void
    {
        $config = $stage['gate_config'];
        $fields = $config['required_fields'] ?? [];
        if (!is_array($config) || !is_array($fields) || !array_is_list($fields)) {
            throw SalesProblems::fromCode('stage_gate_invalid', 409, 'The required fields gate is invalid.');
        }
        foreach ($fields as $path) {
            if (!is_string($path) || $path === '') {
                throw SalesProblems::fromCode('stage_gate_invalid', 409, 'The required fields gate is invalid.');
            }
            $value = $record;
            foreach (explode('.', $path) as $part) {
                $value = is_array($value) ? ($value[$part] ?? null) : null;
            }
            if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) {
                throw SalesProblems::fromCode('stage_required_field_missing', 409, 'A required stage field is missing.');
            }
        }
    }

    /**
     * @param array<string, mixed> $record @param array<string, mixed> $target
     * @return array<string, mixed>
     */
    public function dealChanges(array $record, array $target, ?string $reason, ?string $lostReason, bool $reopenAuthorized): array
    {
        if ($record['pending_gate_stage_id'] !== null) {
            throw SalesProblems::fromCode('stage_workflow_gate_pending', 409, 'A blocking workflow gate is pending.');
        }
        $status = $target['semantics'];
        if ($status === 'lost' && $lostReason === null) {
            throw SalesProblems::fromCode('lost_reason_required', 422, 'A loss reason is required.');
        }
        $reopening = $status === 'open' && $record['status'] !== 'open';
        if ($reopening && $record['commerz_order_id'] !== null) {
            throw SalesProblems::fromCode('deal_locked_by_order', 409, 'A linked order locks the deal.');
        }
        if ($reopening && (!$target['allow_reopen'] || trim($reason ?? '') === '')) {
            throw SalesProblems::fromCode('deal_reopen_invalid', 409, 'The pipeline must allow reopening and a reason is required.');
        }
        if ($reopening && !$reopenAuthorized) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Reopening requires the deal reopen permission.');
        }
        $changes = ['lost_reason_id' => $status === 'lost' ? $lostReason : null];
        if ($status !== 'open') {
            return $changes + [
                'fx_snapshot_locked' => true,
                'win_probability' => $status === 'won' ? 100 : 0,
                'forecast_category' => $status === 'won' ? 'closed_won' : 'omitted',
                'probability_is_manual' => false,
                'forecast_is_manual' => false,
            ];
        }
        if ($reopening || !$record['probability_is_manual']) {
            $changes['win_probability'] = $target['win_probability'];
        }
        if ($reopening || !$record['forecast_is_manual']) {
            $changes['forecast_category'] = $target['default_forecast_category'];
        }

        return $changes;
    }
}
