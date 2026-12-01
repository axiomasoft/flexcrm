<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\UniverCfSafeWorktreeAdapter;

final readonly class ApplySmetaRepairHandler
{
    public function __construct(private UniverCfSafeWorktreeAdapter $worktrees) {}

    /** The draft is the persisted Files preview loaded for this admitted estimate. */
    public function execute(WireContext $context, array $draft, string $approvalId, Closure $commitApproved): array
    {
        if (($draft['requires_hitl_approval'] ?? null) !== true
            || !is_string($draft['preview_id'] ?? null) || !is_string($draft['workbook_id'] ?? null)
            || !is_string($draft['base_revision'] ?? null) || !is_string($draft['preview_sha256'] ?? null)
            || !preg_match('/\A[0-9a-f]{64}\z/', $draft['preview_sha256'])) {
            throw new WireError('smeta_preview_invalid', 422, 'A persisted repair preview is required.');
        }
        return $this->worktrees->apply($context, $draft, $approvalId, $commitApproved);
    }
}
