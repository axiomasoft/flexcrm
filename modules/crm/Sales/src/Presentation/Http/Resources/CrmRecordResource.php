<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Resources;

use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Presentation\Http\Requests\CrmRecordInput;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CrmRecordResource extends JsonResource
{
    /** @param array<string, mixed> $record */
    public function __construct(
        array $record,
        private readonly RecordType $type,
        private readonly ResolvedFieldPolicy $policy,
        private readonly FieldPolicyEnforcerPort $fields,
    ) {
        parent::__construct($record);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->type === RecordType::BankAccount ? CrmRecordInput::presentBankDetails($this->resource) : $this->resource;
        $output = array_intersect_key($row, array_flip(CrmRecordInput::fields($this->type)));

        return $this->fields->projectRead($this->policy, $output);
    }
}
