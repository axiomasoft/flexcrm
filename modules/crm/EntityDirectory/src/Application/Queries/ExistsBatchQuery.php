<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityExistsItemDto;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Operations\OperationContext;

/**
 * EntityAuthority #3 (S01 §3): existence probe reserved for system integrity workers and the 152-FZ erasure
 * orchestrator (`company_mode = system` in the signed context); every other caller receives 403.
 */
#[Operation(
    id: 'entities.exists_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 2000,
    summary: 'Check existence of 1..100 entities for system integrity / 152-FZ erasure workers.',
)]
#[ExposeWire(
    path: '/internal/v1/entities/authority/exists-batch',
    allowedCallers: ['files', 'messenger', 'feed', 'ai', 'central'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.exists')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class ExistsBatchQuery
{
    public function __construct(
        private EntityAuthorityService $authority,
    ) {}

    #[\NoDiscard]
    public function execute(ExistsBatchInput $input, OperationContext $ctx): ExistsBatchOutput
    {
        EntityAuthorityService::assertBatchSize(count($input->items));
        $this->authority->admitInbound($ctx);

        $refs = [];
        foreach ($input->items as $raw) {
            $item = EntityAuthorityService::parseRequestItem($raw, allowMinAclVersion: false);
            $refs[] = new EntityRef($item->type, $item->id);
        }

        $results = array_map(
            static fn (array $row): EntityExistsItemDto => new EntityExistsItemDto($row['type'], $row['id'], $row['exists']),
            $this->authority->exists($refs, $ctx),
        );

        return new ExistsBatchOutput($results);
    }
}
