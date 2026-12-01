<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class LogDailyWorkHandler
{
    public function __construct(private ConstructionRepository $repository) {}

    public function record(array $input): string
    {
        $values = array_intersect_key($input, array_flip(['work_order_id', 'work_date', 'executed_qty', 'estimate_item_id']));
        return $this->repository->write('cns.work.record', $values, static function (ConnectionInterface $db) use ($values): string {
            $company = $db->scalar("SELECT current_setting('flexcrm.company_id')");
            $order = ConstructionRepository::table($db, 'work_orders', $company)->find($values['work_order_id']);
            if ($order === null) {
                throw new NotFoundHttpException();
            }

            return ConstructionRepository::table($db, 'works')->insertGetId($values + [
                'company_id' => $company, 'object_id' => $order->object_id,
                'contractor_crm_company_id' => $order->contractor_crm_company_id,
            ]);
        }, allowSubcontractor: true);
    }
}
