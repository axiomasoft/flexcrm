<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Company\Actions;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Crm\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Crm\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Crm\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Crm\Contracts\RecordType;
use FlexCrm\Modules\Crm\Domain\Duplicate\SearchName;

final readonly class CreateCrmRecordAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private CrmRecordAccess $recordAccess,
        private CrmRecordRepository $records,
        private LocalEntityCapPort $quotas,
        private ?IdempotencyRepository $idempotency = null,
    ) {}

    /** @param list<string> $schema
     * @param array<string, mixed> $input
     * @param array{key: string, hash: string}|null $idempotency
     * @return array{record: array<string, mixed>, policy: \FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy}
     */
    public function execute(RecordType $type, array $schema, array $input, ?string $parentId = null, ?array $idempotency = null): array
    {
        [$parentType, $key] = match ($type) {
            RecordType::Stage => [RecordType::Pipeline, 'pipeline_id'],
            RecordType::Requisite => [RecordType::Company, 'crm_company_id'],
            RecordType::BankAccount => [RecordType::Requisite, 'requisite_id'],
            RecordType::CompanyLink => [RecordType::Contact, 'crm_contact_id'],
            default => [null, null],
        };
        $parent = $parentType === null ? null : $this->recordAccess->snapshot($parentType, $parentId ?? $input[$key]);
        $facts = $parent === null ? null : $this->recordAccess->facts($parentType, $parent);
        $auth = $this->access->prepare($type->permission('create'), $schema, input: $input, resource: $facts);

        $linkCompany = $type === RecordType::CompanyLink
            ? $this->recordAccess->snapshot(RecordType::Company, $input['crm_company_id'])
            : null;
        $linkAuthorization = $linkCompany === null ? null
            : $this->recordAccess->prepare(RecordType::Company, 'view', [], $linkCompany);
        $metric = $type->quota();
        $cap = $metric === null ? null : $this->quotas->prepare($auth->accountId, 'crm.'.$type->value.'.create', $metric, $auth->policyEpoch);

        $record = $this->access->execute($auth, function () use ($auth, $type, $input, $metric, $cap, $parentType, $key, $parent, $facts, $linkCompany, $linkAuthorization, $idempotency): array {
            $scope = 'crm.'.$type->value.'.create';
            if ($idempotency !== null && $this->idempotency !== null) {
                $replay = $this->idempotency->begin($auth->companyId, $scope, $idempotency['key'], $idempotency['hash']);
                if ($replay !== null) {
                    return $replay['payload']['record'];
                }
            }
            $fields = $input;
            if ($parent !== null) {
                if ($parent['company_id'] !== $auth->companyId) {
                    throw CrmRecordAccess::missing();
                }
                $this->recordAccess->check($parentType, $parent, $facts, lock: true);
                $fields[$key] = $parent['id'];
            }
            if ($linkCompany !== null) {
                if ($linkCompany['company_id'] !== $auth->companyId) {
                    throw CrmRecordAccess::missing();
                }
                $this->access->execute($linkAuthorization, fn (): array => $this->recordAccess->check(
                    RecordType::Company, $linkCompany, CrmRecordAccess::resource($linkCompany), lock: true,
                ));
            }
            if ($cap !== null && $metric !== null) {
                $cap->assertAndIncrement($auth->companyId, $metric);
            }
            foreach (['name' => RecordType::Company, 'full_name' => RecordType::Contact] as $name => $card) {
                if ($type === $card) {
                    $fields['owner_id'] = $auth->actorId;
                    $fields['normalized_'.$name] = SearchName::normalize($input[$name]);
                }
            }
            $created = $this->records->create($type, $auth->companyId, $fields);
            if ($idempotency !== null && $this->idempotency !== null) {
                $this->idempotency->complete($auth->companyId, $scope, $idempotency['key'], 201, ['record' => $created]);
            }

            return $created;
        });

        return ['record' => $record, 'policy' => $auth->fields];
    }
}
