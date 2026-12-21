<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Sdk\Attributes\{ExposeRest, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};

#[Operation(
    id: 'feed.polls.close',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Close an open feed poll and destroy ephemeral ballot keys.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/polls/{poll}/close')]
#[RequiresPermission('soc.post.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final class ClosePollAction
{
    /** @var array<string, array{state:string,closed_at:string}> */
    private static array $idempotencyCache = [];

    public function __construct(
        private readonly PollService $polls,
    ) {}

    /** @return array{state:string,closed_at:string} */
    public function handle(
        FeedAccess $access,
        string $pollId,
        string $expectedState = 'open',
        ?string $idempotencyKey = null,
    ): array {
        if (!FeedUuid::isValid($pollId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_id', 'Invalid poll ID.');
        }
        if ($expectedState !== 'open') {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'feed.invalid_expected_state',
                'Poll close requires expectedState=open.',
            );
        }

        $cacheKey = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $cacheKey = $access->companyId().':'.$pollId.':'.trim($idempotencyKey);
            if (isset(self::$idempotencyCache[$cacheKey])) {
                return self::$idempotencyCache[$cacheKey];
            }
        }

        $result = $this->polls->close($access, $pollId);
        $response = [
            'state' => $result['state'],
            'closed_at' => $result['closed_at'],
        ];

        if ($cacheKey !== null) {
            self::$idempotencyCache[$cacheKey] = $response;
        }

        return $response;
    }

    public static function resetIdempotencyCache(): void
    {
        self::$idempotencyCache = [];
    }
}
