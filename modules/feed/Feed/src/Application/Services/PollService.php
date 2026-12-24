<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Ports\PollKeyCipher;
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStore;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class PollService
{
    public function __construct(
        private FeedTransaction $transaction,
        private CompanyFeedStore $store,
        private Polls $polls,
        private FeedEvents $events,
        private FeedEntitlements $entitlements,
        private PollKeyCipher $encryption,
    ) {}

    public function create(FeedAccess $access, FeedPost $post, PollDefinition $poll): string
    {
        $access->require('soc.post.create');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $limit = $this->entitlements->limit($access, 'soc.poll_options_max');
        if ($post->kind !== 'poll' || $post->surface !== 'company.feed' || $post->target !== $access->scope->scopeId) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_post', 'Invalid poll post target or kind.');
        }
        $key = $poll->anonymous && $poll->changeable ? $this->encryption->encrypt(random_bytes(32)) : null;
        $poll->enforceLimit($limit);
        if ($this->store->publish($access, $post) !== $post->id) {
            throw new \LogicException('Feed backend returned a different canonical poll post ID.');
        }
        return $this->transaction->run($access->scope, function () use ($access, $post, $poll, $key): string {
            $this->polls->create($post->id, $post->company($access), $poll, $key);
            $this->events->published($access, $post);

            return $poll->id;
        });
    }

    /** @param list<string> $options */
    public function vote(FeedAccess $access, string $pollId, array $options): void
    {
        $access->require('soc.poll.vote');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        if ($options === [] || !array_is_list($options) || count($options) > 50
            || !array_all($options, static fn (mixed $id): bool => is_string($id) && FeedUuid::isCanonicalLower($id))
            || count($options) !== count(array_unique($options))) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_options', 'Invalid poll options.');
        }

        $this->transaction->run($access->scope, function () use ($access, $pollId, $options): void {
            $poll = $this->polls->find($pollId, forVote: true);
            if (!$poll['open']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.poll_closed', 'Poll is already closed.');
            }
            if ($poll['company_id'] !== $access->scope->scopeId) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Poll belongs to another company.');
            }
            if (!$poll['multiple'] && count($options) !== 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'feed.single_poll_option_required', 'Single poll option required.');
            }

            $this->polls->requireOptions($pollId, $options);
            $actor = $access->scope->actorId;
            $inserted = $this->polls->participate($pollId, $actor, $poll['company_id']);
            if (!$inserted && !$poll['changeable']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.poll_already_voted', 'Actor has already voted in this poll.');
            }
            if ($poll['anonymous']) {
                $token = $poll['changeable']
                    ? hash_hmac('sha256', $pollId.':'.$actor, $this->encryption->decrypt($this->polls->key($pollId)))
                    : null;
                $this->polls->replaceBallot($pollId, $poll['company_id'], $options, $token);
            } else {
                $this->polls->replacePublicVote($pollId, $poll['company_id'], $options, $actor);
            }
            $this->events->pollVoted($access, $pollId, $poll['anonymous'], $poll['total'] + (int) $inserted >= $poll['minimum'], new DateTimeImmutable());
        });
    }

    /** @return array{results_suppressed:bool,vote_count:?int,options:?array} */
    public function results(FeedAccess $access, string $pollId): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        return $this->transaction->run($access->scope, function () use ($pollId): array {
            $poll = $this->polls->find($pollId, forVote: false);
            if ($poll['anonymous'] && $poll['total'] < $poll['minimum']) {
                return ['results_suppressed' => true, 'vote_count' => null, 'options' => null];
            }

            return [
                'results_suppressed' => false,
                'vote_count' => $poll['total'],
                'options' => $this->polls->tally($pollId, $poll['anonymous']),
            ];
        });
    }

    /** @return array{state:string,closed_at:string,transitioned:bool} */
    public function close(FeedAccess $access, string $pollId, ?string $idempotencyKey = null): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');

        $key = trim($idempotencyKey ?? '');
        $digest = $key === '' ? null : hash('sha256', json_encode([
            $access->accountId(), $access->scope->incarnation, $access->scope->binding->recoveryGeneration,
            $access->companyId(), $access->actorId(), $access->scope->activeRoleId, $pollId, $key,
        ], JSON_THROW_ON_ERROR));

        return $this->transaction->run($access->scope, function () use ($access, $pollId, $digest): array {
            $poll = $this->polls->find($pollId, forVote: true);
            if ($poll['company_id'] !== $access->scope->scopeId) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Poll belongs to another company.');
            }
            $isOwner = $poll['author_id'] === $access->actorId();
            $canPublishCompany = in_array('soc.post.publish_company', $access->capabilities, true);
            if (!$canPublishCompany && (!$isOwner || !in_array('soc.post.create', $access->capabilities, true))) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.poll_close_denied', 'Only poll owner can close the poll.');
            }
            // Replay only after rechecking the current actor and the locked poll.
            if ($poll['closed_at'] !== null && $digest !== null && $this->polls->matchesCloseReceipt($pollId, $digest)) {
                return ['state' => 'closed', 'closed_at' => $poll['closed_at'], 'transitioned' => false];
            }
            if (!$poll['open']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.poll_closed', 'Poll is already closed.');
            }

            $closed = $this->polls->close($pollId, $digest);
            if (!$closed['transitioned']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.poll_closed', 'Poll is already closed.');
            }

            return [
                'state' => 'closed',
                'closed_at' => $closed['closed_at'],
                'transitioned' => true,
            ];
        });
    }
}
