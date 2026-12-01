<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Eloquent;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Verticals\Construction\Contracts\IntercompanyMirrorPort;
use FlexCrm\Verticals\Construction\Domain\SubcontractorDtoStripper;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final class ConstructionMirrorRepository implements IntercompanyMirrorPort
{
    public function workOrder(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id): string
    {
        return $this->between($db, $source, $target, static function (ConnectionInterface $db) use ($source, $target, $id): array {
            $row = ConstructionRepository::table($db, 'work_orders', $source->scopeId)
                ->where('assignee_kind', 'l2_holding_subcontractor')->find($id)
                ?? throw new RuntimeException('Intercompany work order is unavailable.');
            $contract = ConstructionRepository::table($db, 'intercompany_contracts', $source->scopeId)
                ->where('role_side', 'gc')->where('counterparty_l2_company_id', $target->scopeId)->find($row->intercompany_contract_id);
            if ($contract === null) {
                throw new RuntimeException('Intercompany contract does not authorize the destination.');
            }
            return SubcontractorDtoStripper::mirrorWorkOrder((array) $row);
        }, static function (ConnectionInterface $db, array $order) use ($source, $target): string {
            $object = ConstructionRepository::table($db, 'objects', $target->scopeId);
            $code = 'L2-WO-'.$order['id'];
            $object->insertOrIgnore(['company_id' => $target->scopeId, 'code' => $code, 'name' => $order['title']]);
            $objectId = (clone $object)->where('code', $code)->value('id');
            $orders = ConstructionRepository::table($db, 'work_orders', $target->scopeId);
            $origin = ['mirror_source_company_id' => $source->scopeId, 'mirror_source_work_order_id' => $order['id']];
            $orders->insertOrIgnore($origin + [
                'company_id' => $target->scopeId, 'object_id' => $objectId, 'title' => $order['title'],
                'assignee_kind' => 'own_crew', 'subcontract_amount_minor' => $order['subcontract_amount_minor'],
            ]);
            return $orders->where($origin)->value('id') ?? throw new RuntimeException('Work order mirror was not persisted.');
        });
    }

    public function signedAct(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id, string $targetEstimateId, array $itemMap): string
    {
        return $this->between($db, $source, $target, static function (ConnectionInterface $db) use ($source, $target, $id): array {
            $act = ConstructionRepository::table($db, 'ks_acts', $source->scopeId)
                ->where('act_direction', 'subcontract_outbound')->whereNotNull('signed_at')->find($id)
                ?? throw new RuntimeException('Signed outbound subcontract act is unavailable.');
            $order = ConstructionRepository::table($db, 'work_orders', $source->scopeId)
                ->where('mirror_source_company_id', $target->scopeId)->find($act->work_order_id)
                ?? throw new RuntimeException('Signed act has no matching intercompany work order.');
            $header = SubcontractorDtoStripper::scalars((array) $act, [
                'act_number', 'act_kind', 'period_from', 'period_to', 'period_excl_vat_minor', 'period_vat_minor',
                'period_incl_vat_minor', 'vat_rate_bps', 'cum_since_start_excl_vat_minor', 'cum_since_year_excl_vat_minor',
                'retention_minor', 'advance_offset_minor', 'gc_fee_minor', 'net_payable_minor',
                'retention_class', 'legal_hold_id', 'legal_hold_until', 'vaulter_ref',
            ]);
            $lines = ConstructionRepository::table($db, 'ks_act_lines', $source->scopeId)->where('ks_act_id', $id)
                ->orderBy('line_no')->get(['id', 'accepted_qty', 'unit_price_minor', 'line_total_minor', 'line_no']);
            return [$order->mirror_source_work_order_id, $header, $lines];
        }, static function (ConnectionInterface $db, array $projection) use ($source, $target, $id, $targetEstimateId, $itemMap): string {
            [$workOrderId, $header, $lines] = $projection;
            $company = $target->scopeId;
            $order = ConstructionRepository::table($db, 'work_orders', $company)->where('assignee_kind', 'l2_holding_subcontractor')
                ->find($workOrderId) ?? throw new RuntimeException('Original work order is unavailable.');
            if (ConstructionRepository::table($db, 'intercompany_contracts', $company)
                ->where('counterparty_l2_company_id', $source->scopeId)->where('id', $order->intercompany_contract_id)->doesntExist()) {
                throw new RuntimeException('Original work order is assigned to a different company.');
            }
            $acts = ConstructionRepository::table($db, 'ks_acts', $company);
            $inserted = $acts->insertOrIgnore($header + [
                'company_id' => $company, 'object_id' => $order->object_id, 'work_order_id' => $order->id,
                'contractor_crm_company_id' => $order->contractor_crm_company_id, 'act_direction' => 'subcontract_inbound',
                'mirror_source_act_id' => $id, 'estimate_id' => $targetEstimateId,
            ]);
            $mirror = $acts->where('mirror_source_act_id', $id)->value('id')
                ?? throw new RuntimeException('Act mirror was not persisted.');
            if ($inserted === 0) {
                return $mirror;
            }
            foreach ($lines as $item) {
                $mapping = $itemMap[$item->id] ?? throw new RuntimeException('Missing local estimate item mapping.');
                $values = (array) $item;
                unset($values['id']);
                ConstructionRepository::table($db, 'ks_act_lines')->insert($values + [
                    'company_id' => $company, 'ks_act_id' => $mirror, 'estimate_item_id' => $mapping['estimate_item_id'],
                    'change_order_id' => $mapping['change_order_id'] ?? null,
                ]);
            }
            $act = ConstructionRepository::table($db, 'ks_acts', $company)->where('id', $mirror);
            foreach (['in_review', 'pending_sign', 'signed_locked'] as $status) {
                $act->update(['status' => $status]);
            }
            return $mirror;
        });
    }

    private function between(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, Closure $read, Closure $write): string
    {
        if (TransactionState::isOpen($db) || !$source->verifyBinding || !$target->verifyBinding
            || $source->accountId !== $target->accountId || $source->incarnation !== $target->incarnation
            || $source->scopeId === $target->scopeId) {
            throw new RuntimeException('Mirroring requires two separate, bound company transactions.');
        }
        foreach ([$source, $target] as $scope) {
            if ($scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
                || $scope->scopeMode !== ScopeMode::Scoped || $scope->visibleScopeIds !== [$scope->scopeId]
                || $scope->activeRoleSlug !== 'ai_agent_service') {
                throw new RuntimeException('A scoped service identity is required in both companies.');
            }
        }
        $projection = TenantSqlTransaction::run($db, $source, function (ConnectionInterface $db) use ($read): array {
            $this->assertWorker($db);
            return $read($db);
        });
        return TenantSqlTransaction::run($db, $target, function (ConnectionInterface $db) use ($write, $projection): string {
            $this->assertWorker($db);
            return $write($db, $projection);
        });
    }

    private function assertWorker(ConnectionInterface $db): void
    {
        if ($db->selectOne("SELECT current_user = 'crm_core_worker' AND NOT rolbypassrls AND NOT rolsuper AS ok
            FROM pg_catalog.pg_roles WHERE rolname = current_user", [], false)?->ok !== true) {
            throw new RuntimeException('Construction mirroring requires the CRM worker role.');
        }
    }
}
