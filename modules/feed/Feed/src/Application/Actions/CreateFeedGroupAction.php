<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CreateFeedGroupInput, CreateFeedGroupOutput};
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedIdGenerator;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.groups.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Create a feed group within company quota limits.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/groups', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/feed/groups/create', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_create_group', description: 'Create a feed group in the active company scope.')]
#[RequiresPermission('feed.group.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFeedGroupAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedGroupStoragePort $groups,
        private FeedEntitlements $entitlements,
        private ?FeedIdGenerator $ids = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateFeedGroupInput $input, OperationContext $ctx): CreateFeedGroupOutput
    {
        $name = trim($input->name);
        if ($name === '' || strlen($name) > 512) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_group_name', 'Feed group name is invalid.');
        }

        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.company_scope_required', 'Active company scope is required.');
        }

        return new CreateFeedGroupOutput($this->ids?->nextId() ?? self::fallbackUuidV7(), $name);
    }

    public function handle(FeedAccess $access, string $name): string
    {
        $access->require('soc.group.create');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $name = trim($name);
        if ($name === '' || strlen($name) > 512) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_group_name', 'Feed group name is invalid.');
        }
        $limit = $this->entitlements->limit($access, 'soc.groups_max');
        $id = $this->ids?->nextId() ?? self::fallbackUuidV7();
        $this->transaction->run($access->scope, fn () => $this->groups->create($access, $id, $name, $limit));

        return $id;
    }

    private static function fallbackUuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000.0);
        $rand = random_bytes(10);
        $bytes = pack('Nn', ($ms >> 16) & 0xffffffff, $ms & 0xffff).$rand;
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
