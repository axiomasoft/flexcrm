<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

final readonly class SigningRegisterRepository
{
    public const int MAX_EXPORT_ROWS = 1000;

    /** @var array<string, list<string>> */
    public const array ALLOWED_SERIES_BY_SUBJECT = [
        'contract' => ['CONTRACT', 'AGREEMENT', 'ACT', 'ADDENDUM'],
        'personnel_case' => ['HR', 'KEDO', 'ORDER', 'STATEMENT'],
    ];

    /** @var list<string> */
    public const array ALLOWED_EXPORT_COLUMNS = [
        'id',
        'subjectType',
        'subjectId',
        'state',
        'legalEntityRef',
        'registrationScopeId',
        'series',
        'year',
        'registrationNumber',
        'registeredAt',
    ];

    /**
     * List and count authorized signing envelopes using a single scoped predicate.
     *
     * @param array<string, mixed> $filters
     * @param list<string> $departmentMemberIds
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string, count: int}
     */
    public function listRegistry(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $scope,
        string $registration,
        array $filters,
        ?string $cursor,
        int $limit,
        array $departmentMemberIds = [],
    ): array {
        $isRegistered = $registration !== 'unregistered';
        $tableAlias = 'r';
        $tsColumn = $isRegistered ? 'r.issued_at' : 'r.created_at';

        [$whereSql, $bindings] = $this->buildScopedWhere(
            companyId: $companyId,
            actorId: $actorId,
            scope: $scope,
            isRegistered: $isRegistered,
            filters: $filters,
            departmentMemberIds: $departmentMemberIds,
        );

        $fromSql = $isRegistered
            ? 'FROM workflows.signing_register r JOIN workflows.signing_envelopes e ON e.company_id = r.company_id AND e.id = r.id'
            : 'FROM workflows.signing_envelopes r';

        $countRow = $db->selectOne(
            "SELECT COUNT(*)::bigint AS total {$fromSql} WHERE {$whereSql}",
            $bindings,
        );
        $total = $countRow !== null ? (int) $countRow->total : 0;

        $pageBindings = $bindings;
        $cursorSql = '';
        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor, $companyId);
            $cursorSql = " AND ({$tsColumn}, r.id) < (:cursor_ts::timestamptz, :cursor_id::uuid)";
            $pageBindings['cursor_ts'] = $decoded['ts'];
            $pageBindings['cursor_id'] = $decoded['id'];
        }

        $pageBindings['page_limit'] = $limit + 1;
        $selectSql = $isRegistered
            ? 'r.id, r.subject_type, r.subject_id, r.state, e.legal_entity_ref, r.registration_scope_id, r.registration_series, r.registration_year, r.registration_no, r.issued_at, e.version, e.created_at'
            : 'r.id, r.subject_type, r.subject_id, r.state, r.legal_entity_ref, r.registration_scope_id, r.registration_series, r.registration_year, r.registration_no, r.issued_at, r.version, r.created_at';

        $rows = $db->select(
            "SELECT {$selectSql} {$fromSql} WHERE {$whereSql}{$cursorSql} ORDER BY {$tsColumn} DESC, r.id DESC LIMIT :page_limit",
            $pageBindings,
        );

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = array_map(fn (object $row): array => $this->formatItem($row), $rows);

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last = $rows[array_key_last($rows)];
            $lastTs = $isRegistered ? (string) $last->issued_at : (string) $last->created_at;
            $nextCursor = $this->encodeCursor($companyId, $lastTs, (string) $last->id);
        }

        return [
            'items' => $items,
            'nextCursor' => $nextCursor,
            'count' => $total,
        ];
    }

    /**
     * Export authorized signing registry rows to RFC 4180 CSV using the exact same scoped predicate.
     *
     * @param array<string, mixed> $filters
     * @param list<string> $columns
     * @param list<string> $departmentMemberIds
     */
    public function exportRegistryCsv(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $scope,
        string $registration,
        array $filters,
        array $columns,
        array $departmentMemberIds = [],
    ): string {
        $isRegistered = $registration !== 'unregistered';
        $tsColumn = $isRegistered ? 'r.issued_at' : 'r.created_at';

        [$whereSql, $bindings] = $this->buildScopedWhere(
            companyId: $companyId,
            actorId: $actorId,
            scope: $scope,
            isRegistered: $isRegistered,
            filters: $filters,
            departmentMemberIds: $departmentMemberIds,
        );

        $fromSql = $isRegistered
            ? 'FROM workflows.signing_register r JOIN workflows.signing_envelopes e ON e.company_id = r.company_id AND e.id = r.id'
            : 'FROM workflows.signing_envelopes r';

        $selectSql = $isRegistered
            ? 'r.id, r.subject_type, r.subject_id, r.state, e.legal_entity_ref, r.registration_scope_id, r.registration_series, r.registration_year, r.registration_no, r.issued_at, e.version, e.created_at'
            : 'r.id, r.subject_type, r.subject_id, r.state, r.legal_entity_ref, r.registration_scope_id, r.registration_series, r.registration_year, r.registration_no, r.issued_at, r.version, r.created_at';

        $bindings['export_limit'] = self::MAX_EXPORT_ROWS;
        $rows = $db->select(
            "SELECT {$selectSql} {$fromSql} WHERE {$whereSql} ORDER BY {$tsColumn} DESC, r.id DESC LIMIT :export_limit",
            $bindings,
        );

        $lines = [implode(',', array_map($this->csvCell(...), $columns))];
        foreach ($rows as $row) {
            $item = $this->formatItem($row);
            $cells = [];
            foreach ($columns as $col) {
                $val = $item[$col] ?? '';
                $cells[] = $this->csvCell($val === null ? '' : (string) $val);
            }
            $lines[] = implode(',', $cells);
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Assign a sequential registration number to an envelope within its server-derived legal entity scope,
     * allowed series, and business-timezone year. Independent of signing state.
     *
     * @return array{envelopeId: string, registrationScopeId: string, series: string, year: int, registrationNumber: int, registeredAt: string, version: int}
     */
    public function registerEnvelope(
        ConnectionInterface $db,
        string $companyId,
        string $envelopeId,
        string $series,
        int $expectedVersion,
        string $idempotencyKey,
        string $businessTimezone = 'Europe/Moscow',
    ): array {
        $row = $db->selectOne(
            'SELECT id, company_id, legal_entity_ref, subject_type, state,
                    registration_scope_id, registration_series, registration_year, registration_no, issued_at, version
             FROM workflows.signing_envelopes
             WHERE company_id = :company_id AND id = :envelope_id
             FOR UPDATE',
            [
                'company_id' => $companyId,
                'envelope_id' => $envelopeId,
            ],
        );

        if ($row === null) {
            // If UPDATE RLS policy hides already-registered rows from FOR UPDATE, read via SELECT policy
            // so idempotent retries return the existing receipt and different-series attempts return 409.
            $row = $db->selectOne(
                'SELECT id, company_id, legal_entity_ref, subject_type, state,
                        registration_scope_id, registration_series, registration_year, registration_no, issued_at, version
                 FROM workflows.signing_envelopes
                 WHERE company_id = :company_id AND id = :envelope_id',
                [
                    'company_id' => $companyId,
                    'envelope_id' => $envelopeId,
                ],
            );
        }

        if ($row === null) {
            throw WorkflowsProblems::fromCode('signing_envelope_not_found', 404, 'Signing envelope not found.');
        }

        $subjectType = (string) $row->subject_type;
        $allowedSeries = self::ALLOWED_SERIES_BY_SUBJECT[$subjectType] ?? [];
        if (!in_array($series, $allowedSeries, true)) {
            throw WorkflowsProblems::fromCode(
                'signing_series_not_allowed_for_subject',
                422,
                sprintf('Series %s is not allowed for subject type %s.', $series, $subjectType),
            );
        }

        // If already registered, support idempotent retry with same series, otherwise reject with 409.
        if ($row->issued_at !== null) {
            if ((string) $row->registration_series === $series) {
                return [
                    'envelopeId' => (string) $row->id,
                    'registrationScopeId' => (string) $row->registration_scope_id,
                    'series' => (string) $row->registration_series,
                    'year' => (int) $row->registration_year,
                    'registrationNumber' => (int) $row->registration_no,
                    'registeredAt' => (string) $row->issued_at,
                    'version' => (int) $row->version,
                ];
            }

            throw WorkflowsProblems::fromCode(
                'signing_envelope_already_registered',
                409,
                'Signing envelope is already registered under a different series.',
            );
        }

        if ((int) $row->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode(
                'signing_envelope_version_conflict',
                409,
                sprintf('Expected version %d does not match current version %d.', $expectedVersion, (int) $row->version),
            );
        }

        // Server-derived scope from immutable legal_entity_ref.
        $scopeId = (string) $row->legal_entity_ref;
        $tz = new DateTimeZone($businessTimezone);
        $year = (int) (new DateTimeImmutable('now', $tz))->format('Y');

        // S01/S09: transaction-scoped advisory lock (never session advisory lock).
        $lockKey = sprintf('signing_reg:%s:%s:%s:%d', $companyId, $scopeId, $series, $year);
        $db->selectOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtext(:lock_key))', [
            'lock_key' => $lockKey,
        ]);

        // Cancelled envelopes retain their registration_no, so MAX+1 never reuses cancelled numbers.
        $maxRow = $db->selectOne(
            'SELECT COALESCE(MAX(registration_no), 0)::bigint AS max_no
             FROM workflows.signing_envelopes
             WHERE company_id = :company_id
               AND registration_scope_id = :scope_id
               AND registration_series = :series
               AND registration_year = :year
               AND registration_no IS NOT NULL',
            [
                'company_id' => $companyId,
                'scope_id' => $scopeId,
                'series' => $series,
                'year' => $year,
            ],
        );

        $nextNo = ($maxRow !== null ? (int) $maxRow->max_no : 0) + 1;

        $updated = $db->selectOne(
            'UPDATE workflows.signing_envelopes
             SET registration_scope_id = :scope_id,
                 registration_series = :series,
                 registration_year = :year,
                 registration_no = :reg_no,
                 issued_at = pg_catalog.clock_timestamp(),
                 version = version + 1,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = :company_id
               AND id = :envelope_id
               AND version = :expected_version
               AND issued_at IS NULL
             RETURNING id, registration_scope_id, registration_series, registration_year, registration_no, issued_at, version',
            [
                'scope_id' => $scopeId,
                'series' => $series,
                'year' => $year,
                'reg_no' => $nextNo,
                'company_id' => $companyId,
                'envelope_id' => $envelopeId,
                'expected_version' => $expectedVersion,
            ],
        );

        if ($updated === null) {
            throw WorkflowsProblems::fromCode('signing_envelope_version_conflict', 409, 'Concurrent registration conflict.');
        }

        return [
            'envelopeId' => (string) $updated->id,
            'registrationScopeId' => (string) $updated->registration_scope_id,
            'series' => (string) $updated->registration_series,
            'year' => (int) $updated->registration_year,
            'registrationNumber' => (int) $updated->registration_no,
            'registeredAt' => (string) $updated->issued_at,
            'version' => (int) $updated->version,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string> $departmentMemberIds
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildScopedWhere(
        string $companyId,
        string $actorId,
        string $scope,
        bool $isRegistered,
        array $filters,
        array $departmentMemberIds,
    ): array {
        $clauses = ['r.company_id = :company_id'];
        $bindings = ['company_id' => $companyId];

        if (!$isRegistered) {
            $clauses[] = 'r.issued_at IS NULL';
        }

        if ($scope === 'own') {
            $clauses[] = 'EXISTS (SELECT 1 FROM workflows.signing_parties sp WHERE sp.company_id = r.company_id AND sp.envelope_id = r.id AND sp.identity_ref = :scope_actor_id)';
            $bindings['scope_actor_id'] = $actorId;
        } elseif ($scope === 'department') {
            $members = $departmentMemberIds !== [] ? $departmentMemberIds : [$actorId];
            $placeholders = [];
            foreach (array_values(array_unique($members)) as $idx => $memberId) {
                $param = 'dept_member_' . $idx;
                $placeholders[] = ':' . $param;
                $bindings[$param] = $memberId;
            }
            $clauses[] = sprintf(
                'EXISTS (SELECT 1 FROM workflows.signing_parties sp WHERE sp.company_id = r.company_id AND sp.envelope_id = r.id AND sp.identity_ref IN (%s))',
                implode(', ', $placeholders),
            );
        }

        if (isset($filters['status']) && is_string($filters['status']) && $filters['status'] !== '') {
            $clauses[] = 'r.state = :filter_status';
            $bindings['filter_status'] = $filters['status'];
        }

        if (isset($filters['series']) && is_string($filters['series']) && $filters['series'] !== '') {
            $clauses[] = 'r.registration_series = :filter_series';
            $bindings['filter_series'] = $filters['series'];
        }

        if (isset($filters['registrationNumber']) && is_int($filters['registrationNumber'])) {
            $clauses[] = 'r.registration_no = :filter_reg_no';
            $bindings['filter_reg_no'] = $filters['registrationNumber'];
        }

        if (isset($filters['partyId']) && is_string($filters['partyId']) && $filters['partyId'] !== '') {
            $clauses[] = 'EXISTS (SELECT 1 FROM workflows.signing_parties spf WHERE spf.company_id = r.company_id AND spf.envelope_id = r.id AND spf.identity_ref = :filter_party_id)';
            $bindings['filter_party_id'] = $filters['partyId'];
        }

        $tsColumn = $isRegistered ? 'r.issued_at' : 'r.created_at';
        if (isset($filters['from']) && is_string($filters['from']) && $filters['from'] !== '') {
            $clauses[] = "{$tsColumn} >= :filter_from::timestamptz";
            $bindings['filter_from'] = $filters['from'];
        }
        if (isset($filters['until']) && is_string($filters['until']) && $filters['until'] !== '') {
            $clauses[] = "{$tsColumn} <= :filter_until::timestamptz";
            $bindings['filter_until'] = $filters['until'];
        }

        if (isset($filters['q']) && is_string($filters['q']) && $filters['q'] !== '') {
            $clauses[] = "(COALESCE(r.registration_series, '') ILIKE :filter_q OR COALESCE(r.registration_no::text, '') ILIKE :filter_q OR r.subject_type ILIKE :filter_q)";
            $bindings['filter_q'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $filters['q']) . '%';
        }

        return [implode(' AND ', $clauses), $bindings];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatItem(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'subjectType' => (string) $row->subject_type,
            'subjectId' => (string) $row->subject_id,
            'state' => (string) $row->state,
            'legalEntityRef' => (string) $row->legal_entity_ref,
            'registrationScopeId' => $row->registration_scope_id !== null ? (string) $row->registration_scope_id : null,
            'series' => $row->registration_series !== null ? (string) $row->registration_series : null,
            'year' => $row->registration_year !== null ? (int) $row->registration_year : null,
            'registrationNumber' => $row->registration_no !== null ? (int) $row->registration_no : null,
            'registeredAt' => $row->issued_at !== null ? (string) $row->issued_at : null,
            'version' => (int) $row->version,
            'createdAt' => (string) $row->created_at,
        ];
    }

    private function encodeCursor(string $companyId, string $ts, string $id): string
    {
        $json = json_encode(['c' => $companyId, 't' => $ts, 'i' => $id], JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{ts: string, id: string}
     */
    private function decodeCursor(string $cursor, string $expectedCompanyId): array
    {
        $padded = strtr($cursor, '-_', '+/') . str_repeat('=', (4 - strlen($cursor) % 4) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_cursor', 422, 'Invalid pagination cursor.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['c'], $decoded['t'], $decoded['i'])) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_cursor', 422, 'Malformed pagination cursor.');
        }

        if ($decoded['c'] !== $expectedCompanyId) {
            throw WorkflowsProblems::fromCode('signing_registry_cursor_tenant_mismatch', 422, 'Pagination cursor does not belong to the active company.');
        }

        return [
            'ts' => (string) $decoded['t'],
            'id' => (string) $decoded['i'],
        ];
    }

    private function csvCell(string $value): string
    {
        // Neutralize spreadsheet formula injection (=, +, -, @, tab, CR).
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }

        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
