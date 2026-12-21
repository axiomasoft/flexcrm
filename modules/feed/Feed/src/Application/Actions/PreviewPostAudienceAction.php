<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;

/**
 * Previews audience eligibility and recipient count for a feed post before publication.
 */
final readonly class PreviewPostAudienceAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedDatabase $database,
        private FeedEntitlements $entitlements,
    ) {}

    /**
     * @return array{surface:string,target_id:string,requires_ack:bool,can_publish:bool,recipient_count:int}
     */
    public function handle(
        FeedAccess $access,
        string $surface,
        string $targetId,
        ?string $departmentPath,
        bool $requiresAck,
    ): array {
        $access->require('soc.post.publish_company');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');

        if (!in_array($surface, ['company.feed', 'dept.feed', 'group.feed', 'holding.feed'], true) || !FeedUuid::isValid($targetId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_audience', 'Invalid feed audience specification.');
        }
        if ($surface === 'holding.feed') {
            $access->require('soc.post.publish_holding');
            if ($requiresAck) {
                throw new DomainProblem(ProblemCategory::Validation, 'feed.holding_ack_unsupported', 'Holding feed posts cannot require acknowledgement.');
            }
            if ($targetId !== $access->scope->accountId || $access->scope->scopeMode !== ScopeMode::HoldingAll) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Holding feed access denied.');
            }
        }
        if ($surface === 'company.feed' && $targetId !== $access->scope->scopeId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Company feed target mismatch.');
        }
        if ($surface === 'dept.feed' && ($departmentPath === null || preg_match('/\A[a-z0-9_]+(?:\.[a-z0-9_]+)*\z/', $departmentPath) !== 1)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_department_path', 'Valid department_path is required for dept.feed.');
        }

        return $this->transaction->run($access->scope, function () use ($access, $surface, $targetId, $departmentPath, $requiresAck): array {
            $db = $this->database->connection();
            $companyId = $surface === 'holding.feed' ? null : $access->scope->scopeId;

            if ($surface === 'dept.feed') {
                $match = $db->selectOne(
                    'SELECT feed.feed_department_matches_v1(?::uuid, ?::uuid, ?::ext.ltree) AS ok',
                    [$companyId, $targetId, $departmentPath],
                    false,
                );
                if (!($match->ok ?? false)) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Department target does not match company.');
                }
            }

            $canRead = $db->selectOne(
                'SELECT feed.can_read_feed_audience_v1(?::uuid, ?::text, ?::ext.ltree, ?::uuid) AS ok',
                [$companyId, $surface, $departmentPath, $surface === 'group.feed' ? $targetId : null],
                false,
            );
            if (!($canRead->ok ?? false)) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Actor cannot publish to the requested audience.');
            }

            $countRow = $db->selectOne(
                'SELECT count(*)::int AS cnt FROM feed.feed_surface_audience_v1(?::uuid, ?::text, ?::ext.ltree, ?::uuid)',
                [$companyId, $surface, $departmentPath, $surface === 'group.feed' ? $targetId : null],
                false,
            );

            return [
                'surface' => $surface,
                'target_id' => $targetId,
                'requires_ack' => $requiresAck,
                'can_publish' => true,
                'recipient_count' => (int) ($countRow->cnt ?? 0),
            ];
        });
    }
}
