<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application;

use Closure;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;

final class ProposeSmetaRepairWireHandler
{
    public function execute(WireCall $call, Closure $licensed, Closure $createFilesWorktree): array
    {
        $context = $call->context;
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai' || $context->companyId === null
            || $context->companyMode->isSystem() || !$licensed($context, 'vert.construction.smeta_ai')) {
            throw new WireError('smeta_not_licensed', 403, 'Estimate repair is unavailable.');
        }
        $preview = $createFilesWorktree($call);
        $input = $call->payload();
        if (($preview['requires_hitl_approval'] ?? null) !== true || !is_string($preview['preview_id'] ?? null)
            || !is_string($preview['preview_sha256'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $preview['preview_sha256'])
            || !is_string($preview['workbook_id'] ?? null) || $preview['workbook_id'] !== ($input->workbook_id ?? null)
            || !is_string($preview['base_revision'] ?? null) || $preview['base_revision'] !== ($input->base_revision ?? null)
            || !is_array($preview['changed_ranges'] ?? null) || count($preview['changed_ranges']) > 10_064) {
            throw new WireError('worktree_unconfirmed', 503, 'An isolated Files worktree is required.', true);
        }
        $ranges = [];
        foreach ($preview['changed_ranges'] as $change) {
            $change = (array) $change;
            if (!is_string($change['sheet_id'] ?? null) || strlen($change['sheet_id']) > 255
                || !is_string($change['range'] ?? null) || !preg_match('/\A[A-Z0-9:]{1,40}\z/', $change['range'])) {
                throw new WireError('worktree_unconfirmed', 503, 'The worktree change list is invalid.', true);
            }
            $ranges[] = ['sheet_id' => $change['sheet_id'], 'range' => $change['range']];
        }
        return [
            'preview_id' => $preview['preview_id'], 'workbook_id' => $preview['workbook_id'],
            'base_revision' => $preview['base_revision'], 'preview_sha256' => $preview['preview_sha256'],
            'changed_ranges' => $ranges, 'requires_hitl_approval' => true,
        ];
    }
}
