<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Http\Requests;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use Brick\Math\Exception\MathException;
use Closure;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

final class CommerceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'store_id' => ['required', 'uuid'],
            'channel_id' => ['required', 'uuid'],
        ];
    }

    public function validationData(): array
    {
        return $this->query();
    }

    public function dataFor(string $kind, string $operation): array
    {
        if (in_array($operation, ['list', 'show'], true)) {
            return Validator::make($this->query(), [
                'after' => ['sometimes', 'uuid'],
                'quote_kind' => ['sometimes', 'in:quote_request,staged_quote,negotiated_quote'],
                'limit' => ['sometimes','integer:strict','between:1,100'],
                'kind' => ['sometimes','in:receipt,transfer,count,writeoff,reversal'],
                'state' => ['sometimes','in:draft,posting,in_transit,posted,reversed,uncertain,cancelled'],
            ])->validate();
        }

        $input = $this->isJson() ? $this->json()->all() : $this->request->all();
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($input);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }
        $rules = match ($kind) {
            'products', 'price-lists' => $this->catalogRules($kind, $operation),
            'quotes' => $this->quoteRules($operation),
            'inventory' => $this->inventoryRules($operation),
            'orders' => match ($operation) {
                'create' => ['quote_id' => ['required', 'uuid']],
                'change' => ['line_id' => ['required', 'uuid'], 'quantity' => ['required', 'integer:strict', 'between:1,1000000'],
                    'version' => ['required', 'integer:strict', 'min:1'], 'note' => ['sometimes', 'string', 'max:1000']],
                'reconcile_stock' => [
                    'warehouseId' => ['required', 'uuid'],
                    'action' => ['required', 'in:reconcile,reserve,fulfill,ship,release_remaining'],
                    'expectedVersion' => ['required', 'integer:strict', 'min:1'],
                    'fulfillmentId' => ['sometimes', 'nullable', 'uuid'],
                    'trackingNumber' => ['sometimes', 'nullable', 'string', 'max:128'],
                    'carrier' => ['sometimes', 'nullable', 'string', 'max:128'],
                    'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
                    'lines' => ['sometimes', 'array', 'list', 'max:100'],
                ],
                default => [],
            },
            default => [],
        };
        if (array_diff_key($input, $rules) !== []) {
            throw CommerceProblems::invalid();
        }

        return Validator::make($input, $rules)->validate();
    }

    private function catalogRules(string $kind, string $operation): array
    {
        if ($operation === 'delete') {
            return [];
        }
        $presence = $operation === 'create' ? 'required' : 'sometimes';
        $code = [$presence, 'string', 'max:27', 'regex:/\A[a-z0-9][a-z0-9-]*\z/'];
        if ($kind === 'products') {
            $fields = [
                'handle' => $code, 'name' => [$presence, 'string', 'max:191'], 'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            ];

            return $operation === 'create' ? $fields + [
                'product_kind' => ['sometimes', 'in:service,digital,physical'], 'sku' => ['sometimes', 'string', 'max:154'],
            ] : $fields;
        }

        return [
            'code' => $code, 'name' => [$presence, 'string', 'max:255'], 'priority' => ['sometimes', 'integer:strict', 'between:-1000000,1000000'],
            'prices' => ['sometimes', 'array', 'list', 'max:100'],
            'prices.*' => ['required', 'array:variant_id,amount_minor'],
            'prices.*.variant_id' => ['required', 'uuid', 'distinct'],
            'prices.*.amount_minor' => ['required', self::minorUnits(...)],
        ] + ($operation === 'create' ? ['currency' => ['sometimes', 'regex:/\A[A-Z]{3}\z/']] : []);
    }

    private function quoteRules(string $operation): array
    {
        return match ($operation) {
            'request' => [
                'deal_id' => ['required', 'uuid'], 'deal_version' => ['sometimes', 'integer:strict', 'min:1'],
                'business_unit_id' => ['required', 'uuid'], 'buyer_id' => ['required', 'uuid'],
                'currency' => ['sometimes', 'regex:/\A[A-Z]{3}\z/'], 'note' => ['sometimes', 'string', 'max:2000'],
                'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'lines.*' => ['required', 'array:line_id,variant_id,quantity,unit_price_minor'],
                'lines.*.variant_id' => ['required', 'uuid', 'distinct'],
            ] + self::lineRules('required') + self::addressRules('shipping_address') + self::addressRules('billing_address'),
            'stage', 'update' => [
                'valid_until' => ['sometimes', 'date_format:Y-m-d\TH:i:sP'],
                'note' => ['sometimes', 'string', 'max:2000'],
                'lines' => ['sometimes', 'array', 'list', 'max:100'],
                'lines.*' => ['required', 'array:line_id,quantity,unit_price_minor'],
            ] + self::lineRules('sometimes'),
            'renegotiate' => ['comment' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }

    private function inventoryRules(string $operation): array
    {
        if ($operation === 'list' || $operation === 'show' || $operation === 'operation_status') return [];
        if ($operation === 'cancel') return ['expectedVersion' => ['required','integer:strict','min:1']];
        if ($operation === 'preview_variance') return ['expectedVersion' => ['required','integer:strict','min:1']];
        if ($operation === 'post') return ['expectedVersion' => ['required','integer:strict','min:1'], 'inventoryRevision' => ['sometimes','string','max:128'], 'confirmVariance' => ['sometimes','boolean']];
        if ($operation === 'receive') return ['expectedVersion' => ['required','integer:strict','min:1'], 'lines' => ['sometimes','array','list','max:100']];
        if ($operation === 'reverse') return ['expectedVersion' => ['required','integer:strict','min:1'], 'reason' => ['required','string','min:1','max:2000']];
        if ($operation === 'update') return ['expectedVersion' => ['required','integer:strict','min:1'], 'basisRef' => ['sometimes','nullable','string','max:500'], 'documentAt' => ['sometimes','date_format:Y-m-d\TH:i:sP'], 'reason' => ['sometimes','nullable','string','max:2000'], 'lines' => ['sometimes','array','list','min:1','max:100'], 'lines.*' => ['required','array'], 'lines.*.variantId' => ['required','uuid'], 'lines.*.quantity' => ['required','integer:strict','min:0'], 'lines.*.expectedOnHand' => ['sometimes','nullable','integer:strict','min:0'], 'lines.*.unit' => ['required','string','max:16']];
        return ['kind'=>['required','in:receipt,transfer,count,writeoff'],'warehouseId'=>['required','uuid'],'targetWarehouseId'=>['sometimes','uuid'],'documentAt'=>['required','date_format:Y-m-d\TH:i:sP'],'basisRef'=>['sometimes','nullable','string','max:500'],'reason'=>['sometimes','nullable','string','max:2000'],'lines'=>['required','array','list','min:1','max:100'],'lines.*'=>['required','array'],'lines.*.variantId'=>['required','uuid'],'lines.*.quantity'=>['required','integer:strict','min:0'],'lines.*.expectedOnHand'=>['sometimes','nullable','integer:strict','min:0'],'lines.*.unit'=>['required','string','max:16']];
    }

    private static function addressRules(string $key): array
    {
        return [
            $key => ['sometimes', 'array:country,region,city,postal_code,lines,recipient,phone', 'min:1'],
            $key.'.country' => ['required_with:'.$key, 'regex:/\A[A-Z]{2}\z/'],
            $key.'.region' => ['sometimes', 'regex:/\A[A-Z]{2}-[A-Z0-9]{1,3}\z/'],
            $key.'.city' => ['required_with:'.$key, 'string', 'max:126'],
            $key.'.postal_code' => ['sometimes', 'string', 'max:24'],
            $key.'.lines' => ['required_with:'.$key, 'array', 'list', 'min:1', 'max:4'],
            $key.'.lines.*' => ['required', 'string', 'max:191'],
            $key.'.recipient' => ['sometimes', 'string', 'max:191'],
            $key.'.phone' => ['sometimes', 'string', 'max:32'],
        ];
    }

    private static function lineRules(string $quantity): array
    {
        return [
            'lines.*.line_id' => ['required', 'distinct', 'regex:/\A[A-Za-z0-9_.:\-]{1,64}\z/'],
            'lines.*.quantity' => [$quantity, 'integer:strict', 'between:1,1000000'],
            'lines.*.unit_price_minor' => ['sometimes', self::minorUnits(...)],
        ];
    }

    private static function minorUnits(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            if (ZeroFloatAssertion::parseMinorUnitsInt($value) >= 0) {
                return;
            }
        } catch (InvalidArgumentException|MathException) {
            // The input is outside the PostgreSQL bigint range or is not an exact integer.
        }
        $fail('The :attribute must be a nonnegative bigint in minor units.');
    }
}
