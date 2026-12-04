<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Guards;

use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use LogicException;

/**
 * Domain LegalHold & deletion guard (`402-ФЗ` / `S12`) under canonical PSR-4 `FlexCrm\Modules\DocumentVault\Domain\Guards`.
 */
final readonly class FlexCrmNodeDeletionGuard
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private ?LegalHoldRepository $holds = null,
        private ?NodeRepository $nodes = null,
    ) {}

    /**
     * Fails closed with HTTP 423 (`files.blocked_by_legal_hold`) when any target node or drive has an active LegalHold
     * or when LegalHold custody lookup is unavailable.
     *
     * @param list<string> $nodeIds
     */
    public function assertCanDelete(
        string $accountId,
        string $companyId,
        string $driveId,
        array $nodeIds,
    ): void {
        if (preg_match(self::UUID_PATTERN, $companyId) !== 1 || preg_match(self::UUID_PATTERN, $driveId) !== 1) {
            throw DocumentVaultProblems::fromCode('legal_hold_custody_unavailable', 423, detail: 'Valid company and drive UUIDs are required for LegalHold verification.');
        }

        foreach ($nodeIds as $nodeId) {
            if (preg_match(self::UUID_PATTERN, $nodeId) !== 1) {
                throw DocumentVaultProblems::fromCode('legal_hold_custody_unavailable', 423, detail: 'Valid node UUIDs are required for LegalHold verification.');
            }
        }

        if ($this->holds === null && $this->nodes === null) {
            throw DocumentVaultProblems::fromCode(
                'legal_hold_custody_unavailable',
                423,
                detail: 'LegalHold custody verification requires at least one LegalHoldRepository or NodeRepository.',
            );
        }

        if ($this->holds !== null) {
            try {
                if ($this->holds->blocksDeletion($companyId, $driveId, $nodeIds)) {
                    throw DocumentVaultProblems::legalHoldLocked();
                }
            } catch (LogicException) {
                throw DocumentVaultProblems::fromCode('legal_hold_custody_unavailable', 423, detail: 'LegalHold custody state could not be verified.');
            }
        }

        if ($this->nodes !== null) {
            if ($nodeIds === []) {
                if ($this->nodes->hasActiveLegalHold($accountId, $companyId, $driveId)) {
                    throw DocumentVaultProblems::legalHoldLocked();
                }
                $afterId = null;
                $seenCursors = [];
                do {
                    $page = $this->nodes->listChildren($accountId, $companyId, $driveId, null, $afterId, 100);
                    foreach ($page['items'] as $child) {
                        $childId = (string) ($child['id'] ?? $child['node_id'] ?? '');
                        if ($childId !== '' && $this->nodes->hasActiveLegalHold($accountId, $companyId, $childId)) {
                            throw DocumentVaultProblems::legalHoldLocked();
                        }
                    }
                    $next = $page['next_cursor'] ?? null;
                    if ($next === null || $next === '' || isset($seenCursors[$next])) {
                        break;
                    }
                    $seenCursors[$next] = true;
                    $afterId = $next;
                } while (true);

                return;
            }

            foreach ($nodeIds as $nodeId) {
                if ($this->nodes->hasActiveLegalHold($accountId, $companyId, $nodeId)) {
                    throw DocumentVaultProblems::legalHoldLocked();
                }
            }
        }
    }
}
