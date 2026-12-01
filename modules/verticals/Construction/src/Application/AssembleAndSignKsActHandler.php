<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Verticals\Construction\Contracts\KsActSigningPort;
use FlexCrm\Verticals\Construction\Domain\Ks3CumulativeCalculator;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class AssembleAndSignKsActHandler
{
    public function __construct(
        private ConstructionRepository $repository,
        private Ks3CumulativeCalculator $calculator,
        private KsActSigningPort $signing,
    ) {}

    public function assemble(array $input): string
    {
        return $this->repository->write('cns.ks_act.create', $input, function (ConnectionInterface $db) use ($input): string {
            $company = self::company($db);
            $header = array_intersect_key($input, array_flip([
                'object_id', 'estimate_id', 'work_order_id', 'act_number', 'act_kind', 'act_direction', 'period_from', 'period_to',
            ]));
            if (isset($header['work_order_id'])) {
                $order = ConstructionRepository::table($db, 'work_orders', $company)->find($header['work_order_id']);
                if ($order === null) {
                    throw new NotFoundHttpException();
                }
                $header['contractor_crm_company_id'] = $order->contractor_crm_company_id;
            }

            $total = BigInteger::zero();
            $lines = [];
            foreach ($input['lines'] as $index => $item) {
                $line = array_intersect_key($item, array_flip(['estimate_item_id', 'change_order_id', 'accepted_qty', 'unit_price_minor']));
                $amount = BigDecimal::of($line['accepted_qty'])->multipliedBy($line['unit_price_minor'])
                    ->toScale(0, RoundingMode::HalfUp)->toBigInteger();
                $total = $total->plus($amount);
                $lines[] = $line + ['line_no' => $index + 1, 'line_total_minor' => $amount->toInt(), 'company_id' => $company];
            }

            $id = ConstructionRepository::table($db, 'ks_acts')->insertGetId(
                $header + $this->calculator->calculate($total->toInt()) + ['company_id' => $company],
            );
            foreach ($lines as $line) {
                ConstructionRepository::table($db, 'ks_act_lines')->insert($line + ['ks_act_id' => $id]);
            }
            return $id;
        }, allowSubcontractor: true);
    }

    public function submitForReview(string $id): void
    {
        $this->repository->write('cns.ks_act.create', [], static function (ConnectionInterface $db) use ($id): void {
            $act = ConstructionRepository::table($db, 'ks_acts', self::company($db))->where('id', $id);
            if ($act->where('status', 'draft')->update(['status' => 'in_review']) !== 1) {
                throw new ConflictHttpException();
            }
        }, allowSubcontractor: true);
    }

    public function reserve(string $id): string
    {
        return $this->repository->write('cns.ks_act.sign', [], function (ConnectionInterface $db) use ($id): string {
            $company = self::company($db);
            $query = ConstructionRepository::table($db, 'ks_acts', $company)->where('id', $id);
            $act = (clone $query)->lockForUpdate()->first() ?? throw new NotFoundHttpException();
            if ($act->status === 'pending_sign' && $act->signing_operation_id !== null) {
                return $act->signing_operation_id;
            }
            if ($act->status !== 'in_review') {
                throw new ConflictHttpException();
            }
            $lines = ConstructionRepository::table($db, 'ks_act_lines', $company)
                ->where('ks_act_id', $id)->orderBy('line_no')->orderBy('id')->get()->all();
            $operation = (string) Str::uuid7();
            $amounts = $this->cumulativeAmounts($db, $act);
            $snapshot = self::snapshot((object) ($amounts + (array) $act), $lines);
            $query->update($amounts + [
                'status' => 'pending_sign', 'signing_operation_id' => $operation, 'render_job_id' => null, 'render_target' => null,
                'signing_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
            return $operation;
        });
    }

    public function dispatch(WireContext $context, string $id, array $target): string
    {
        $driveId = $target['target_drive_id'] ?? '';
        $folderId = $target['target_folder_node_id'] ?? '';
        if (!is_string($driveId) || !Str::isUuid($driveId) || !is_string($folderId) || !Str::isUuid($folderId)) {
            throw new \InvalidArgumentException('A verified Files drive and folder are required.');
        }
        $target = ['target_drive_id' => $driveId, 'target_folder_node_id' => $folderId];
        $pending = $this->repository->write('cns.ks_act.sign', [], static function (ConnectionInterface $db) use ($id, $context, $target): object {
            $company = self::company($db);
            if ($company !== $context->companyId) {
                throw new ConflictHttpException();
            }
            $query = ConstructionRepository::table($db, 'ks_acts', $company)->where('status', 'pending_sign')->where('id', $id);
            $act = (clone $query)->lockForUpdate()->first() ?? throw new NotFoundHttpException();
            if ($act->signing_operation_id === null) {
                throw new ConflictHttpException();
            }
            if ($act->render_target === null) {
                $query->update(['render_target' => json_encode($target, JSON_THROW_ON_ERROR)]);
            } elseif (json_decode($act->render_target, true, flags: JSON_THROW_ON_ERROR) != $target) {
                throw new ConflictHttpException();
            }
            return $act;
        });
        if ($pending->render_job_id !== null) {
            return $pending->render_job_id;
        }
        $job = $this->signing->render($context, $pending->signing_operation_id, $id,
            json_decode($pending->signing_snapshot, true, flags: JSON_THROW_ON_ERROR), $target);

        $this->repository->write('cns.ks_act.sign', [], static function (ConnectionInterface $db) use ($id, $pending, $job): void {
            $query = ConstructionRepository::table($db, 'ks_acts', self::company($db))->where('id', $id)
                ->where('signing_operation_id', $pending->signing_operation_id);
            if ((clone $query)->where('status', 'pending_sign')->whereNull('render_job_id')->update(['render_job_id' => $job]) !== 1
                && $query->where('render_job_id', $job)->doesntExist()) {
                throw new ConflictHttpException();
            }
        });

        return $job;
    }

    /** Apply a verified Files completion inside the admitted consumer transaction. */
    public function complete(ConnectionInterface $db, array $receipt): void
    {
        if (($receipt['source_entity_type'] ?? null) !== 'cns_ks_act') {
            return;
        }
        $query = ConstructionRepository::table($db, 'ks_acts', self::company($db))->where('id', $receipt['source_entity_id'])
            ->where('render_job_id', $receipt['render_job_id']);
        $act = (clone $query)->lockForUpdate()->first() ?? throw new ConflictHttpException();
        if ($act->signed_at !== null && $act->vaulter_ref === $receipt['vaulter_ref']) {
            return;
        }
        if ($act->status !== 'pending_sign' || !is_string($receipt['vaulter_ref'] ?? null)
            || !str_starts_with($receipt['vaulter_ref'], 'vaulter:') || !Str::isUuid($receipt['legal_hold_id'] ?? '')) {
            throw new ConflictHttpException();
        }
        $query->update(['status' => 'signed_locked', 'vaulter_ref' => $receipt['vaulter_ref'],
            'legal_hold_id' => $receipt['legal_hold_id'], 'legal_hold_until' => $receipt['hold_until']]);
    }

    private function cumulativeAmounts(ConnectionInterface $db, object $act): array
    {
        $signed = ConstructionRepository::table($db, 'ks_acts', $act->company_id)
            ->where('estimate_id', $act->estimate_id)->where('act_direction', $act->act_direction)
            ->where('work_order_id', $act->work_order_id)->whereNotNull('signed_at')->where('act_kind', '<>', 'ks3');
        $prior = (clone $signed)->where('period_to', '<', $act->period_from);
        $priorForYear = (clone $prior)->where('period_to', '>=', substr($act->period_to, 0, 4).'-01-01');
        $period = $act->act_kind === 'ks3'
            ? self::sum((clone $signed)->whereBetween('period_to', [$act->period_from, $act->period_to]))
            : BigInteger::of($act->period_excl_vat_minor)->toInt();

        return $this->calculator->calculate($period, self::sum($prior), self::sum($priorForYear), $act->vat_rate_bps);
    }

    private static function sum(\Illuminate\Database\Query\Builder $query): int
    {
        return BigInteger::of((string) $query->sum('period_excl_vat_minor'))->toInt();
    }

    private static function snapshot(object $act, array $lines): array
    {
        $header = array_diff_key((array) $act, array_flip([
            'status', 'updated_at', 'legal_hold_id', 'legal_hold_until', 'vaulter_ref',
            'signed_at', 'signing_operation_id', 'render_job_id', 'signing_snapshot', 'render_target',
        ]));
        return [
            'header' => self::encodeMoney($header),
            'lines' => array_map(static fn (object $line): array => self::encodeMoney((array) $line), $lines),
        ];
    }

    private static function encodeMoney(array $row): array
    {
        foreach ($row as $field => $value) {
            if (str_ends_with($field, '_minor') && $value !== null) {
                $row[$field] = (string) $value;
            }
        }
        return $row;
    }

    private static function company(ConnectionInterface $db): string
    {
        return $db->scalar("SELECT current_setting('flexcrm.company_id')");
    }
}
