<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListEntityFilesInput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
        public int $limit = 50,
    ) {}
}

final readonly class EntityFileSummaryItem
{
    public function __construct(
        public string $nodeId,
        public string $title,
        public string $mimeType,
        public int $sizeBytes,
    ) {}
}

final readonly class ListEntityFilesOutput
{
    /**
     * @param list<EntityFileSummaryItem> $files
     */
    public function __construct(
        public string $driveId,
        public array $files,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'entities.records.list_files',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'List DocumentVault file attachments bound to a CRM entity drive.',
)]
#[ExposeMcp(
    name: 'entities_list_files',
    description: 'List files stored inside the DocumentVault entity drive for a CRM entity.',
    readOnlyHint: true,
)]
#[RequiresPermission('entities.record.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListEntityFilesQuery
{
    /**
     * @param ?Closure(OperationContext, string, string, int): array{drive_id: string, files: list<array{node_id: string, title: string, mime_type: string, size_bytes: int}>} $filesReader
     */
    public function __construct(
        private ?Closure $filesReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListEntityFilesInput $in, OperationContext $ctx): ListEntityFilesOutput
    {
        if ($this->filesReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'entities.files_reader_unbound',
                detail: 'Entity files reader is not bound in the current runtime context.',
            );
        }

        $limit = max(1, min(100, $in->limit));
        $data = ($this->filesReader)($ctx, $in->entityTypeKey, $in->entityId, $limit);
        $items = [];
        foreach ($data['files'] as $file) {
            $items[] = new EntityFileSummaryItem(
                nodeId: (string) $file['node_id'],
                title: (string) $file['title'],
                mimeType: (string) $file['mime_type'],
                sizeBytes: (int) $file['size_bytes'],
            );
        }

        return new ListEntityFilesOutput(
            driveId: (string) $data['drive_id'],
            files: $items,
            totalCount: count($items),
        );
    }
}
