<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\{AnnouncementTargets, Polls};
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class ReadPostOutcomeRepository
{
    public function __construct(
        private FeedDatabase $database,
        private AnnouncementTargets $targets,
        private Polls $polls,
    ) {}

    /**
     * @return array{
     *     post_id:string,
     *     kind:string,
     *     comments_count:int,
     *     requires_ack:bool,
     *     ack_deadline_at:?string,
     *     acknowledged_by_actor:bool,
     *     actor_acknowledged_at:?string,
     *     ack_report:?array<string,mixed>,
     *     poll:?array<string,mixed>
     * }
     */
    public function read(
        FeedAccess $access,
        string $postId,
        ?string $afterUserId,
        int $limit,
    ): array {
        $db = $this->database->connection();
        $meta = $db->selectOne(
            'SELECT post_id, company_id, kind, requires_ack, ack_deadline_at, comments_count, author_id
             FROM feed.feed_post_meta
             WHERE post_id = ?',
            [$postId],
            false,
        );
        if ($meta === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.post_not_found', 'Feed post not found.');
        }
        if ($meta->company_id !== null && $meta->company_id !== $access->companyId()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Post belongs to another company.');
        }

        $actorAck = $db->selectOne(
            'SELECT acknowledged_at FROM feed.feed_announcements_ack WHERE post_id = ? AND user_id = ?',
            [$postId, $access->actorId()],
            false,
        );

        $canReadAckReport = ((string) $meta->author_id === $access->actorId())
            || in_array('soc.post.publish_company', $access->capabilities, true);

        $ackReport = null;
        if ($meta->requires_ack === true && $canReadAckReport) {
            $ackReport = $this->targets->ackReport(
                $postId,
                $access->actorId(),
                in_array('soc.post.publish_company', $access->capabilities, true),
                $afterUserId,
                $limit,
            );
        }

        $pollOutcome = null;
        if ((string) $meta->kind === 'poll') {
            $pollRow = $db->selectOne(
                'SELECT poll_id, question, is_anonymous, allow_multiple, allow_vote_change,
                        k_anonymity_min, closes_at, closed_at,
                        closed_at IS NULL AND closes_at > clock_timestamp() AS open,
                        total_voters
                 FROM feed.feed_polls
                 WHERE post_id = ?',
                [$postId],
                false,
            );
            if ($pollRow !== null) {
                $pollId = (string) $pollRow->poll_id;
                $isAnonymous = $pollRow->is_anonymous === true;
                $totalVoters = (int) $pollRow->total_voters;
                $kMin = (int) $pollRow->k_anonymity_min;
                $suppressed = $isAnonymous && $totalVoters < $kMin;

                $pollOutcome = [
                    'poll_id' => $pollId,
                    'question' => (string) $pollRow->question,
                    'state' => $pollRow->open === true ? 'open' : 'closed',
                    'is_anonymous' => $isAnonymous,
                    'allow_multiple' => $pollRow->allow_multiple === true,
                    'allow_vote_change' => $pollRow->allow_vote_change === true,
                    'k_anonymity_min' => $kMin,
                    'closes_at' => (string) $pollRow->closes_at,
                    'closed_at' => $pollRow->closed_at !== null ? (string) $pollRow->closed_at : null,
                    'results_suppressed' => $suppressed,
                    'vote_count' => $suppressed ? null : $totalVoters,
                    'options' => $suppressed ? null : $this->polls->tally($pollId, $isAnonymous),
                ];
            }
        }

        return [
            'post_id' => (string) $meta->post_id,
            'kind' => (string) $meta->kind,
            'comments_count' => (int) $meta->comments_count,
            'requires_ack' => $meta->requires_ack === true,
            'ack_deadline_at' => $meta->ack_deadline_at !== null ? (string) $meta->ack_deadline_at : null,
            'acknowledged_by_actor' => $actorAck !== null,
            'actor_acknowledged_at' => $actorAck !== null ? (string) $actorAck->acknowledged_at : null,
            'ack_report' => $ackReport,
            'poll' => $pollOutcome,
        ];
    }
}
