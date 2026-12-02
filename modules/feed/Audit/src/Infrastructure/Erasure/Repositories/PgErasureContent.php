<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;

/**
 * Audit-local adapter delegating Feed-owned erasure to the intra-cell FeedSubjectErasure contract.
 * Cross-cell Messenger/Notifications/Reverb erasure is executed exclusively over signed Wire RPC.
 */
final readonly class PgErasureContent
{
    public function __construct(private FeedSubjectErasure $feedErasure) {}

    public function purgeFeed(ScopeContext $scope, array $job, int $limit): ?array
    {
        return $this->feedErasure->purgeBatch(
            $scope,
            (string) $job['id'],
            (string) $job['subject_id'],
            (string) $job['subject_type'],
            (string) $job['erasure_mode'],
            (string) $job['lease_token'],
            $job['held_artifacts'] ?? [],
            $job['checkpoint'] ?? [],
            $limit,
        );
    }
}
