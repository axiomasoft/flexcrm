<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class PrepareDealQuoteRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    /**
     * Locks and validates the deal row for quote preparation.
     *
     * @return array{id: string, status: string, currency: string, version: int, commerz_order_id: ?string}
     */
    public function requireOpenDeal(array $store, string $dealId, ?int $expectedVersion = null): array
    {
        $db = $this->database->connection();
        $row = $db->table('crm.crm_deals')->useWritePdo()
            ->where(['company_id' => $store['company_id'], 'id' => $dealId])
            ->whereNull('archived_at')
            ->lock('FOR UPDATE NOWAIT')
            ->first(['id', 'status', 'currency', 'version', 'commerz_order_id']);

        if ($row === null) {
            throw CommerceProblems::missing();
        }

        $deal = [
            'id' => (string) $row->id,
            'status' => (string) $row->status,
            'currency' => (string) $row->currency,
            'version' => (int) ($row->version ?? 1),
            'commerz_order_id' => $row->commerz_order_id !== null ? (string) $row->commerz_order_id : null,
        ];

        if ($deal['status'] !== 'open' || $deal['commerz_order_id'] !== null) {
            throw CommerceProblems::conflict();
        }

        if ($expectedVersion !== null && $deal['version'] !== $expectedVersion) {
            throw CommerceProblems::conflict();
        }

        return $deal;
    }
}
