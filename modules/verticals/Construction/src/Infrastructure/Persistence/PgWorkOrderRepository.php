<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrder;
use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrderProgress;
use Illuminate\Database\ConnectionInterface;

final readonly class PgWorkOrderRepository implements WorkOrderRepository
{
    public function __construct(private ConnectionInterface $db) {}

    public function findById(string $accountId, string $companyId, string $workOrderId, bool $forUpdate = false): ?WorkOrder
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, order_number,
                   title, status, contractor_company_id, assignee_user_id, supervisor_user_id,
                   planned_start_date, planned_end_date, planned_amount_minor,
                   created_at, updated_at
              FROM vert_construction.cns_work_orders
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->selectOne($sql, [$accountId, $companyId, $workOrderId]);

        return $row !== null ? $this->hydrateOrder((array) $row) : null;
    }

    public function listBySite(string $accountId, string $companyId, string $siteId, ?string $status = null): array
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, order_number,
                   title, status, contractor_company_id, assignee_user_id, supervisor_user_id,
                   planned_start_date, planned_end_date, planned_amount_minor,
                   created_at, updated_at
              FROM vert_construction.cns_work_orders
             WHERE account_id = ? AND company_id = ? AND site_id = ?
            SQL;

        $params = [$accountId, $companyId, $siteId];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY order_number ASC';

        $rows = $this->db->select($sql, $params);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateOrder((array) $row);
        }

        return $out;
    }

    public function save(WorkOrder $workOrder): void
    {
        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_work_orders (
                id, account_id, company_id, site_id, estimate_id, order_number,
                title, status, contractor_company_id, assignee_user_id, supervisor_user_id,
                planned_start_date, planned_end_date, planned_amount_minor,
                created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                title = EXCLUDED.title,
                status = EXCLUDED.status,
                contractor_company_id = EXCLUDED.contractor_company_id,
                assignee_user_id = EXCLUDED.assignee_user_id,
                supervisor_user_id = EXCLUDED.supervisor_user_id,
                planned_start_date = EXCLUDED.planned_start_date,
                planned_end_date = EXCLUDED.planned_end_date,
                planned_amount_minor = EXCLUDED.planned_amount_minor,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $workOrder->id,
            $workOrder->accountId,
            $workOrder->companyId,
            $workOrder->siteId,
            $workOrder->estimateId,
            $workOrder->orderNumber,
            $workOrder->title,
            $workOrder->status,
            $workOrder->contractorCompanyId,
            $workOrder->assigneeUserId,
            $workOrder->supervisorUserId,
            $workOrder->plannedStartDate->format('Y-m-d'),
            $workOrder->plannedEndDate->format('Y-m-d'),
            $workOrder->plannedAmountMinor,
            $workOrder->createdAt->format(DateTimeImmutable::ATOM),
            $workOrder->updatedAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    public function findProgressById(string $accountId, string $companyId, string $progressId, bool $forUpdate = false): ?WorkOrderProgress
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, site_id, work_order_id, estimate_item_id,
                   reported_date, reported_quantity::text AS reported_quantity,
                   accepted_quantity::text AS accepted_quantity, acceptance_status,
                   array_to_json(evidence_file_ids)::text AS evidence_file_ids_json,
                   submitted_by, reviewed_by, reviewed_at, review_comment,
                   included_in_ks2_id, created_at
              FROM vert_construction.cns_work_order_progress
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->selectOne($sql, [$accountId, $companyId, $progressId]);

        return $row !== null ? $this->hydrateProgress((array) $row) : null;
    }

    public function listProgressByIds(string $accountId, string $companyId, array $progressIds, bool $forUpdate = false): array
    {
        if ($progressIds === []) {
            return [];
        }

        $unique = array_values(array_unique($progressIds));
        sort($unique, SORT_STRING);
        $placeholders = implode(', ', array_fill(0, count($unique), '?'));

        $sql = sprintf(<<<'SQL'
            SELECT id, account_id, company_id, site_id, work_order_id, estimate_item_id,
                   reported_date, reported_quantity::text AS reported_quantity,
                   accepted_quantity::text AS accepted_quantity, acceptance_status,
                   array_to_json(evidence_file_ids)::text AS evidence_file_ids_json,
                   submitted_by, reviewed_by, reviewed_at, review_comment,
                   included_in_ks2_id, created_at
              FROM vert_construction.cns_work_order_progress
             WHERE account_id = ? AND company_id = ? AND id IN (%s)
             ORDER BY reported_date ASC, id ASC
            SQL, $placeholders);

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $rows = $this->db->select($sql, [$accountId, $companyId, ...$unique]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateProgress((array) $row);
        }

        return $out;
    }

    public function listProgressByOrder(string $accountId, string $companyId, string $workOrderId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, work_order_id, estimate_item_id,
                   reported_date, reported_quantity::text AS reported_quantity,
                   accepted_quantity::text AS accepted_quantity, acceptance_status,
                   array_to_json(evidence_file_ids)::text AS evidence_file_ids_json,
                   submitted_by, reviewed_by, reviewed_at, review_comment,
                   included_in_ks2_id, created_at
              FROM vert_construction.cns_work_order_progress
             WHERE account_id = ? AND company_id = ? AND work_order_id = ?
             ORDER BY reported_date ASC, created_at ASC
            SQL, [$accountId, $companyId, $workOrderId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateProgress((array) $row);
        }

        return $out;
    }

    public function saveProgress(WorkOrderProgress $progress): void
    {
        $uuidArrayLiteral = '{'.implode(',', $progress->evidenceFileIds).'}';

        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_work_order_progress (
                id, account_id, company_id, site_id, work_order_id, estimate_item_id,
                reported_date, reported_quantity, accepted_quantity, acceptance_status,
                evidence_file_ids, submitted_by, reviewed_by, reviewed_at, review_comment,
                included_in_ks2_id, created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?::numeric(18,6), ?::numeric(18,6), ?,
                ?::uuid[], ?, ?, ?, ?,
                ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                accepted_quantity = EXCLUDED.accepted_quantity,
                acceptance_status = EXCLUDED.acceptance_status,
                reviewed_by = EXCLUDED.reviewed_by,
                reviewed_at = EXCLUDED.reviewed_at,
                review_comment = EXCLUDED.review_comment,
                included_in_ks2_id = EXCLUDED.included_in_ks2_id
            SQL, [
            $progress->id,
            $progress->accountId,
            $progress->companyId,
            $progress->siteId,
            $progress->workOrderId,
            $progress->estimateItemId,
            $progress->reportedDate->format('Y-m-d'),
            $progress->reportedQuantityFixed6,
            $progress->acceptedQuantityFixed6,
            $progress->acceptanceStatus,
            $uuidArrayLiteral,
            $progress->submittedBy,
            $progress->reviewedBy,
            $progress->reviewedAt?->format(DateTimeImmutable::ATOM),
            $progress->reviewComment,
            $progress->includedInKs2Id,
            $progress->createdAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateOrder(array $row): WorkOrder
    {
        return new WorkOrder(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            estimateId: (string) $row['estimate_id'],
            orderNumber: (string) $row['order_number'],
            title: (string) $row['title'],
            status: (string) $row['status'],
            contractorCompanyId: isset($row['contractor_company_id']) ? (string) $row['contractor_company_id'] : null,
            assigneeUserId: (string) $row['assignee_user_id'],
            supervisorUserId: (string) $row['supervisor_user_id'],
            plannedStartDate: new DateTimeImmutable((string) $row['planned_start_date'], new DateTimeZone('UTC')),
            plannedEndDate: new DateTimeImmutable((string) $row['planned_end_date'], new DateTimeZone('UTC')),
            plannedAmountMinor: (int) $row['planned_amount_minor'],
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable((string) $row['updated_at'], new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateProgress(array $row): WorkOrderProgress
    {
        $rawFiles = $row['evidence_file_ids_json'] ?? '[]';
        /** @var list<string> $files */
        $files = is_string($rawFiles) ? (json_decode($rawFiles, true, 512, JSON_THROW_ON_ERROR) ?: []) : [];

        return new WorkOrderProgress(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            workOrderId: (string) $row['work_order_id'],
            estimateItemId: (string) $row['estimate_item_id'],
            reportedDate: new DateTimeImmutable((string) $row['reported_date'], new DateTimeZone('UTC')),
            reportedQuantityFixed6: (string) $row['reported_quantity'],
            acceptedQuantityFixed6: isset($row['accepted_quantity']) ? (string) $row['accepted_quantity'] : null,
            acceptanceStatus: (string) $row['acceptance_status'],
            evidenceFileIds: array_values(array_map('strval', $files)),
            submittedBy: (string) $row['submitted_by'],
            reviewedBy: isset($row['reviewed_by']) ? (string) $row['reviewed_by'] : null,
            reviewedAt: isset($row['reviewed_at']) ? new DateTimeImmutable((string) $row['reviewed_at'], new DateTimeZone('UTC')) : null,
            reviewComment: isset($row['review_comment']) ? (string) $row['review_comment'] : null,
            includedInKs2Id: isset($row['included_in_ks2_id']) ? (string) $row['included_in_ks2_id'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        );
    }
}
