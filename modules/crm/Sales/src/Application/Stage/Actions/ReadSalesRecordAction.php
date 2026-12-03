<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Contracts\CrmProblem;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class ReadSalesRecordAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private ScopedDatabasePort $database,
        private SalesRecordRepository $records,
    ) {}

    /** @return array<string, mixed> */
    public function execute(SalesEntity $entity, string $id): array
    {
        $snapshot = $this->database->run(fn (): array => $this->records->findVisible($entity, $id));
        return $this->read($entity, $snapshot);
    }

    /** @return list<array<string, mixed>> */
    public function page(SalesEntity $entity, ?string $after): array
    {
        $auth = $this->access->prepare('crm.'.$entity->value.'.view', SalesRecordFields::readable($entity), collection: true);
        $records = $this->access->execute($auth, fn (): array => $this->records->page($entity, $after));
        $visible = [];
        foreach ($records as $record) {
            try {
                $visible[] = $this->read($entity, $record);
            } catch (WireError|CrmProblem $error) {
                if (!in_array($error->errorCode, ['authorization_denied', 'resource_not_found'], true)) {
                    throw $error;
                }
            }
        }

        return $visible;
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    private function read(SalesEntity $entity, array $snapshot): array
    {
        $id = $snapshot['id'];
        $facts = StageTransitioner::facts($snapshot);
        $auth = $this->access->prepare('crm.'.$entity->value.'.view', SalesRecordFields::readable($entity), resource: $facts);
        $record = $this->access->execute($auth, function () use ($entity, $id, $facts): array {
            $record = $this->records->findVisible($entity, $id);
            if (StageTransitioner::facts($record) !== $facts) {
                throw new CrmProblem('authorization_changed', 409, 'The CRM record changed. Refresh and retry.');
            }

            return $record;
        });

        return $this->fields->projectRead($auth->fields, SalesRecordFields::project($entity, $record));
    }
}
