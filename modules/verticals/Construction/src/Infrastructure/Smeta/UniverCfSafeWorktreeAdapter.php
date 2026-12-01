<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Smeta;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;

final class UniverCfSafeWorktreeAdapter
{
    /** The Files port atomically consumes approval and compares the current workbook revision when committing. */
    public function apply(WireContext $context, array $draft, string $approvalId, Closure $commitApproved): array
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'files' || $context->companyId === null
            || $context->companyMode->isSystem() || !preg_match('/\Aat1:[a-zA-Z0-9_-]{8,128}\z/', $approvalId)) {
            throw new WireError('smeta_approval_required', 403, 'A verified human approval is required.');
        }
        return $commitApproved($context, [
            'tool' => 'construction.apply_smeta_repair', 'permission' => 'cns.estimate.edit',
            'approval_id' => $approvalId, 'approval_max_age_seconds' => 300,
            'preview_id' => $draft['preview_id'], 'workbook_id' => $draft['workbook_id'],
            'expected_revision' => $draft['base_revision'], 'preview_sha256' => $draft['preview_sha256'],
        ]);
    }
}
