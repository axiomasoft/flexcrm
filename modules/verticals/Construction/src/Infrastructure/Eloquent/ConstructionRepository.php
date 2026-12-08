<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Eloquent;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalTombstoneResolver;
use FlexCrm\Verticals\Construction\Contracts\ConstructionQueries;
use FlexCrm\Verticals\Construction\Domain\SubcontractorDtoStripper;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class ConstructionRepository implements ConstructionQueries, VerticalTombstoneResolver
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private ScopedDatabasePort $database,
    ) {}

    public function objects(): array
    {
        return $this->list('objects', 'cns.object.view', [
            'id', 'code', 'name', 'status', 'object_kind', 'contract_amount_excl_vat_minor', 'default_vat_rate_bps',
        ], SubcontractorDtoStripper::object(...));
    }

    public function workOrders(): array
    {
        return $this->list('work_orders', 'cns.work_order.view', [
            'id', 'object_id', 'title', 'status', 'assignee_kind', 'subcontract_amount_minor',
            'chatom_channel_id', 'vaulter_photo_folder_id',
        ], SubcontractorDtoStripper::workOrder(...));
    }

    public function acts(): array
    {
        return $this->list('ks_acts', 'cns.ks_act.view', [
            'id', 'object_id', 'work_order_id', 'act_number', 'act_kind', 'act_direction', 'status',
            'period_from', 'period_to', 'period_excl_vat_minor', 'period_vat_minor',
            'period_incl_vat_minor', 'net_payable_minor', 'cum_since_start_excl_vat_minor', 'cum_since_year_excl_vat_minor',
        ]);
    }

    public function resolveSummary(string $entityType, string $entityId): ?array
    {
        if ($entityType !== 'cns_object' || !$this->database->isActive()) {
            return null;
        }

        $row = self::table($this->database->connection(), 'objects', $this->database->scope()->scopeId)
            ->where('id', $entityId)->first(['id', 'name', 'status']);
        return $row === null ? null : (array) $row;
    }

    public function write(string $permission, array $input, Closure $work, bool $allowSubcontractor = false): mixed
    {
        $fields = array_keys($input);
        if (isset($input['lines'][0])) {
            foreach (array_keys($input['lines'][0]) as $key) {
                $fields[] = 'lines.'.$key;
            }
        }
        $auth = $this->access->prepare($permission, $fields, 'vert.construction.enabled', $input);
        $this->assertScope($auth, $allowSubcontractor);

        return $this->access->execute($auth, $work);
    }

    public static function table(ConnectionInterface $db, string $table, ?string $company = null): Builder
    {
        $physical = 'vert_construction.cns_'.$table;
        if (in_array($table, ['estimates', 'estimate_items', 'work_orders'], true)) {
            $moved = 'vert_construction.cns_object_'.$table;
            $objectColumn = $table === 'estimate_items' ? 'section_id' : 'object_id';
            // Select the object relation on either side of the site-pack upgrade.
            $physical = $db->scalar(<<<'SQL'
                SELECT CASE WHEN to_regclass(?) IS NOT NULL THEN ?
                    WHEN EXISTS (SELECT FROM pg_catalog.pg_attribute
                        WHERE attrelid = to_regclass(?) AND attname = ? AND NOT attisdropped) THEN ? END
                SQL, [$moved, $moved, $physical, $objectColumn, $physical], false)
                ?? throw new \LogicException('The Construction object pack is unavailable.');
        }
        $query = $db->table($physical);
        return $company === null ? $query : $query->where('company_id', $company);
    }

    private function list(string $table, string $permission, array $fields, ?Closure $subcontractorProjection = null): array
    {
        $auth = $this->access->prepare($permission, $fields, 'vert.construction.enabled', collection: true);
        $this->assertScope($auth, true);

        return $this->access->execute($auth, function (ConnectionInterface $db) use ($auth, $table, $fields, $subcontractorProjection): array {
            $rows = self::table($db, $table, $auth->companyId)->orderBy('id')->limit(100)->get($fields);
            return $rows->map(function (object $row) use ($auth, $subcontractorProjection): array {
                $record = (array) $row;
                if ($auth->activeRoleSlug === 'cns_subcontractor_viewer' && $subcontractorProjection !== null) {
                    $record = $subcontractorProjection($record);
                }
                return $this->fields->projectRead($auth->fields, $record);
            })->all();
        });
    }

    private function assertScope(PreparedAuthorization $auth, bool $allowSubcontractor): void
    {
        $subcontractor = $auth->activeRoleSlug === 'cns_subcontractor_viewer';
        $allowed = $subcontractor
            ? $allowSubcontractor && $auth->dataScope === 'own'
            : in_array($auth->dataScope, ['company', 'holding_all', 'holding_subtree'], true);
        if (!$allowed || $auth->condition !== [] || $auth->stageScope !== []
            || !in_array($auth->companyId, $auth->companyScopeIds, true)) {
            throw new AuthorizationException();
        }
    }
}
