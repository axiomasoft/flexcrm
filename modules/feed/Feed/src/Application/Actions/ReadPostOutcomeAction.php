<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dtos\ReadPostOutcomeInput;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\ReadPostOutcomeRepository;
use FlexCrm\Sdk\Attributes\{ExposeRest, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement};

#[Operation(
    id: 'feed.posts.read_outcome',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    summary: 'Read unified post outcome (comments, acknowledgement status/report, and poll results).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/posts/{post}/outcome')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class ReadPostOutcomeAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private ReadPostOutcomeRepository $repository,
        private FeedEntitlements $entitlements,
    ) {}

    /** @return array<string,mixed> */
    public function handle(FeedAccess $access, ReadPostOutcomeInput $input): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        if (!FeedUuid::isValid($input->postId) || ($input->cursor !== null && !FeedUuid::isValid($input->cursor))) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_outcome_query', 'Invalid post outcome query.');
        }
        $limit = min(max($input->limit, 1), 100);

        return $this->transaction->run($access->scope, fn (): array => $this->repository->read(
            $access,
            $input->postId,
            $input->cursor,
            $limit,
        ));
    }
}
