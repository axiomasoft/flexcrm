<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Presentation\Http\Requests;

use Illuminate\Http\Request;

final class ConstructionRequest
{
    public static function data(Request $request, string $resource): array
    {
        $money = ['integer', 'min:0'];
        $quantity = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0(?:\.0{1,4})?\z/'];

        return $request->validate(match ($resource) {
            'object', 'object_update' => [
                'code' => $resource === 'object' ? 'required|string|max:64' : 'prohibited',
                'name' => ($resource === 'object' ? 'required' : 'sometimes').'|string|max:200',
                'object_kind' => 'sometimes|string|max:64', 'contract_amount_excl_vat_minor' => $money,
            ],
            'request' => ['object_id' => 'required|uuid', 'request_kind' => 'required|in:material,subcontract', 'title' => 'required|string|max:200'],
            'order' => [
                'object_id' => 'required|uuid', 'title' => 'required|string|max:200',
                'assignee_kind' => 'required|in:own_crew,external_subcontractor,l2_holding_subcontractor',
                'wbs_node_id' => 'nullable|uuid',
                'intercompany_contract_id' => 'required_if:assignee_kind,l2_holding_subcontractor|nullable|uuid',
                'contractor_crm_company_id' => 'required_if:assignee_kind,external_subcontractor|nullable|uuid',
                'subcontract_amount_minor' => $money,
            ],
            'work' => [
                'work_order_id' => 'required|uuid', 'estimate_item_id' => 'nullable|uuid',
                'work_date' => 'required|date_format:Y-m-d', 'executed_qty' => $quantity,
            ],
            'act' => [
                'object_id' => 'required|uuid', 'estimate_id' => 'required|uuid',
                'work_order_id' => 'required_if:act_direction,subcontract_inbound,subcontract_outbound|nullable|uuid',
                'act_number' => 'required|string|max:96', 'act_kind' => 'required|in:ks2,ks3,ks2_ks3_bundle',
                'act_direction' => 'required|in:client_outbound,subcontract_inbound,subcontract_outbound',
                'period_from' => 'required|date_format:Y-m-d', 'period_to' => 'required|date_format:Y-m-d|after_or_equal:period_from',
                'lines' => 'present|array|list|max:250', 'lines.*' => 'required|array:estimate_item_id,change_order_id,accepted_qty,unit_price_minor',
                'lines.*.estimate_item_id' => 'required|uuid', 'lines.*.change_order_id' => 'nullable|uuid',
                'lines.*.accepted_qty' => $quantity, 'lines.*.unit_price_minor' => ['required', ...$money],
            ],
        });
    }
}
