<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Request\Services;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Domain\Duplicate\SearchName;

final readonly class PrepareConversionCounterparties
{
    public function __construct(
        private AccessPipelinePort $access,
        private CrmRecordAccess $recordAccess,
        private CrmRecordRepository $records,
        private LocalEntityCapPort $quotas,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return \Closure(): array{company: ?string, contact: ?string}
     */
    public function prepare(array $input): \Closure
    {
        $company = $this->prepareCard(RecordType::Company, $input['crm_company_id'] ?? null, $input['company_name'] ?? null);
        $contact = $this->prepareCard(RecordType::Contact, $input['contact_id'] ?? null, $input['contact_name'] ?? null);

        return static fn (): array => ['company' => $company(), 'contact' => $contact()];
    }

    /** @return \Closure(): ?string */
    private function prepareCard(RecordType $type, ?string $id, ?string $name): \Closure
    {
        if ($id !== null) {
            $record = $this->recordAccess->snapshot($type, $id);
            $facts = $this->recordAccess->facts($type, $record);
            $authorization = $this->recordAccess->prepare($type, 'view', [], $record, facts: $facts);
            if ($record['company_id'] !== $authorization->companyId) {
                throw CrmRecordAccess::missing();
            }

            return fn (): string => $this->access->execute($authorization,
                fn (): string => $this->recordAccess->check($type, $record, $facts, lock: true)['id']);
        }
        if ($name === null) {
            return static fn (): ?string => null;
        }
        $nameField = $type === RecordType::Company ? 'name' : 'full_name';
        $fields = [$nameField => $name];
        if ($type === RecordType::Company) {
            $fields['entity_kind'] = 'other';
        }
        $authorization = $this->access->prepare($type->permission('create'), array_keys($fields), input: $fields);
        $metric = $type->quota();
        $cap = $metric === null ? null : $this->quotas->prepare(
            $authorization->accountId, 'crm.'.$type->value.'.create', $metric, $authorization->policyEpoch,
        );

        return fn (): string => $this->access->execute($authorization, function () use ($authorization, $cap, $metric, $type, $nameField, $name, $fields): string {
            if ($cap !== null && $metric !== null) {
                $cap->assertAndIncrement($authorization->companyId, $metric);
            }

            return $this->records->create($type, $authorization->companyId, $fields + [
                'owner_id' => $authorization->actorId,
                'normalized_'.$nameField => SearchName::normalize($name),
            ])['id'];
        });
    }
}
