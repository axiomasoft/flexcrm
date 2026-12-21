<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedPublication;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Services\AnnouncementReminders;
use FlexCrm\Modules\Feed\Application\Services\PostPublishCoordinator;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStore;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Domain\ValueObjects\FeedRichDocument;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;

final readonly class PublishFeedPostAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private CompanyFeedStore $store,
        private FeedPublication $publication,
        private FeedEntitlements $entitlements,
        private AnnouncementReminders $reminders,
        private FeedEvents $events,
        private ?ConnectionResolverInterface $connections = null,
        private ?PostPublishCoordinator $coordinator = null,
    ) {}

    /**
     * @param list<array<string,mixed>> $attachments
     * @param list<array{subject_company_id:string,subject_type:string,subject_id:string}> $subjects
     * @return array<string,mixed>
     */
    public function handle(
        FeedAccess $access,
        FeedPost $post,
        array $attachments = [],
        array $subjects = [],
        ?string $idempotencyKey = null,
    ): array {
        $access->require('soc.post.publish_company');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        if ($attachments !== []) {
            $count = count($attachments);
            $limit = $this->entitlements->limit($access, 'soc.post_attachments_max');
            if ($count > 10 || ($limit !== null && BigInteger::of($limit)->isLessThan($count))) {
                throw new DomainProblem(ProblemCategory::EntitlementRequired, 'feed.quota_exceeded', 'Post attachment quota exceeded.');
            }
            throw new DomainProblem(ProblemCategory::Validation, 'feed.media_association_unavailable', 'Feed media association unavailable.');
        }
        if ($post->surface === 'company.feed' && $post->target !== $access->scope->scopeId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Feed access denied.');
        }
        if ($post->surface === 'holding.feed') {
            $access->require('soc.post.publish_holding');
            if ($post->target !== $access->scope->accountId || $access->scope->scopeMode !== \FlexChassis\Kernel\Scope\ScopeMode::HoldingAll) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Holding feed access denied.');
            }
        }
        if ($post->requiresAck) {
            $this->entitlements->requireFeature($access, 'soc.announcements.requires_ack');
        }

        if ($this->connections !== null && $this->connections->connection('pgsql')->transactionLevel() !== 0) {
            throw new LogicException('PublishFeedPostAction must start outside any open database transaction.');
        }

        // Durable async intent path when an Idempotency-Key and coordinator are provided.
        if ($idempotencyKey !== null && $this->coordinator !== null) {
            return $this->coordinator->enqueue($access, $post, $idempotencyKey, $subjects);
        }

        // Tx1: Execute SocKit post publication strictly outside any outer database transaction.
        $externalId = $this->store->publish($access, $post);
        $document = $post->body === null ? null : FeedRichDocument::fromPlainText($post->body)->toArray();

        // Tx2: Idempotent host projection + subject refs + announcement target enrollment + outbox event.
        $this->transaction->run($access->scope, function () use ($access, $post, $externalId, $document, $subjects): void {
            $this->publication->add($access, $post, $this->store->driver(), $externalId, $document);
            if ($subjects !== []) {
                $this->publication->addSubjects($access, $post, $subjects);
            }
            if ($post->requiresAck) {
                $this->publication->enrollTargets($post->id);
            }
            $this->events->published($access, $post);
        });
        $result = ['post_id' => $post->id];
        if ($post->requiresAck) {
            $result['reminders_scheduled'] = $this->reminders->dispatch($access, $post->id);
        }

        return $result;
    }
}
