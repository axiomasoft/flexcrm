<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Company\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;

final readonly class ReadCrmRecordsAction
{
    public function __construct(
        private AccessPipeline $access,
        private CrmRecordAccess $recordAccess,
        private CrmRecordRepository $records,
    ) {}

    /** @param list<string> $fields @return array{record: array<string, mixed>, policy: ResolvedFieldPolicy} */
    public function show(RecordType $type, array $fields, string $id, ?string $parentId = null): array
    {
        $row = $this->recordAccess->snapshot($type, $id);
        CrmRecordAccess::assertParent($type, $row, $parentId);

        return $this->read($type, $fields, $row);
    }

    /** @param list<string> $fields @return list<array{record: array<string, mixed>, policy: ResolvedFieldPolicy}> */
    public function page(RecordType $type, array $fields, ?string $after, ?string $parent): array
    {
        $auth = $this->access->prepare($type->permission('view'), $fields, collection: true);
        $rows = $this->access->execute($auth, fn (): array => $this->records->page($type, $after, $parent));
        $visible = [];
        foreach ($rows as $row) {
            try {
                $visible[] = $this->read($type, $fields, $row);
            } catch (DomainProblem $error) {
                if (!in_array($error->legacyV1Code() ?? $error->errorCode, ['authorization_denied', 'resource_not_found'], true)) {
                    throw $error;
                }
            }
        }

        return $visible;
    }

    /** @param list<string> $fields @param array<string, mixed> $row @return array{record: array<string, mixed>, policy: ResolvedFieldPolicy} */
    private function read(RecordType $type, array $fields, array $row): array
    {
        $facts = $this->recordAccess->facts($type, $row);
        $auth = $this->recordAccess->prepare($type, 'view', $fields, $row, facts: $facts);
        $current = $this->access->execute($auth, fn (): array => $this->recordAccess->check($type, $row, $facts));

        return ['record' => $current, 'policy' => $auth->fields];
    }
}
