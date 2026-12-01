<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class ManageRequestAndWorkOrderHandler
{
    public function __construct(private ConstructionRepository $repository) {}

    public function request(array $input): string
    {
        return $this->create('requests', 'cns.request.create', array_intersect_key($input,
            array_flip(['object_id', 'request_kind', 'title'])));
    }

    public function workOrder(array $input): string
    {
        return $this->create('work_orders', 'cns.work_order.create', array_intersect_key($input, array_flip([
            'object_id', 'title', 'wbs_node_id', 'intercompany_contract_id', 'assignee_kind',
            'contractor_crm_company_id', 'subcontract_amount_minor',
        ])));
    }

    private function create(string $table, string $permission, array $values): string
    {
        return $this->repository->write($permission, $values, static fn (ConnectionInterface $db): string =>
            ConstructionRepository::table($db, $table)->insertGetId($values + [
                'company_id' => $db->scalar("SELECT current_setting('flexcrm.company_id')"),
            ]));
    }
}
