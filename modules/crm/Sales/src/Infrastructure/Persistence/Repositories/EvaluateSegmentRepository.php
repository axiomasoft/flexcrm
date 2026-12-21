<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class EvaluateSegmentRepository
{
    public const MAX_RULE_DEPTH = 5;
    public const MAX_RULE_CONDITIONS = 50;
    public const MAX_STATIC_CONTACTS = 500;

    /** Allowlisted filterable fields; any other field is rejected (fail-closed). */
    public const ALLOWED_FIELDS = [
        'contact.owner_id',
        'contact.source_id',
        'contact.has_email',
        'contact.has_phone',
        'contact.created_at',
        'deal.owner_id',
        'deal.stage_id',
        'deal.amount_minor',
        'lead.owner_id',
        'lead.source_id',
    ];

    public const ALLOWED_OPERATORS = ['eq', 'neq', 'in', 'gte', 'lte', 'exists'];

    public function __construct(private ScopedDatabasePort $database) {}

    /**
     * Validate a segment rule tree (AND/OR depth <= 5, conditions <= 50, strict field allowlist).
     *
     * @param array<string, mixed> $rule
     */
    public function validateRuleTree(array $rule): void
    {
        $conditions = 0;
        $this->walkRule($rule, 1, $conditions);
        if ($conditions > self::MAX_RULE_CONDITIONS) {
            throw SalesProblems::invalidInput('Segment rules cannot exceed 50 conditions.');
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function walkRule(array $node, int $depth, int &$conditions): void
    {
        if ($depth > self::MAX_RULE_DEPTH) {
            throw SalesProblems::invalidInput('Segment rule nesting depth cannot exceed 5.');
        }

        if (isset($node['logic'])) {
            $logic = strtoupper((string) $node['logic']);
            if (!in_array($logic, ['AND', 'OR'], true)) {
                throw SalesProblems::invalidInput('Rule group logic must be AND or OR.');
            }
            $children = $node['conditions'] ?? null;
            if (!is_array($children) || $children === []) {
                throw SalesProblems::invalidInput('Rule group must contain a non-empty conditions array.');
            }
            foreach ($children as $child) {
                if (!is_array($child)) {
                    throw SalesProblems::invalidInput('Each condition must be an object.');
                }
                $this->walkRule($child, $depth + 1, $conditions);
            }
            return;
        }

        $conditions++;
        $field = (string) ($node['field'] ?? '');
        $op = (string) ($node['op'] ?? '');
        if (!in_array($field, self::ALLOWED_FIELDS, true)) {
            throw SalesProblems::fromCode(
                'segment_field_not_allowed',
                403,
                "Filter field '{$field}' is not allowed.",
            );
        }
        if (!in_array($op, self::ALLOWED_OPERATORS, true)) {
            throw SalesProblems::invalidInput("Unsupported operator '{$op}'.");
        }
    }

    /**
     * @param ?array<string, mixed> $rule
     * @param list<string> $staticContactIds
     * @return array<string, mixed>
     */
    public function createSegment(
        string $name,
        string $mode,
        string $ownerId,
        ?array $rule,
        array $staticContactIds,
    ): array {
        return $this->database->run(function () use ($name, $mode, $ownerId, $rule, $staticContactIds): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $segmentId = UuidV7::generate();

            $row = $db->selectOne(<<<'SQL'
                INSERT INTO sales.segments (company_id, id, name, owner_id, mode, rules, rule_version)
                VALUES (?, ?, ?, ?, ?, ?::jsonb, 1)
                RETURNING id, name, owner_id, mode, rules, rule_version, created_at
                SQL, [
                    $companyId,
                    $segmentId,
                    trim($name),
                    strtolower($ownerId),
                    $mode,
                    $rule !== null ? json_encode($rule, JSON_THROW_ON_ERROR) : null,
                ]);

            if ($mode === 'static' && $staticContactIds !== []) {
                $this->insertMembers($db, $companyId, $segmentId, 1, $staticContactIds, $ownerId);
            }

            return $this->formatSegmentRow((array) $row, $mode === 'static' ? count($staticContactIds) : null);
        });
    }

    /**
     * Create a new immutable rule_version for an existing segment.
     *
     * @param ?array<string, mixed> $rule
     * @param ?list<string> $staticContactIds
     * @return array<string, mixed>
     */
    public function updateSegment(
        string $segmentId,
        int $expectedVersion,
        string $actorId,
        ?string $name,
        ?array $rule,
        ?array $staticContactIds,
    ): array {
        return $this->database->run(function () use ($segmentId, $expectedVersion, $actorId, $name, $rule, $staticContactIds): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $id = strtolower($segmentId);

            $latest = $db->selectOne(<<<'SQL'
                SELECT id, name, owner_id, mode, rules, rule_version, created_at
                FROM sales.segments
                WHERE company_id = ? AND id = ? AND archived_at IS NULL
                ORDER BY rule_version DESC
                LIMIT 1
                FOR UPDATE
                SQL, [$companyId, $id]);

            if ($latest === null) {
                throw SalesProblems::fromCode('segment_not_found', 404, 'Segment not found.');
            }
            $latestArr = (array) $latest;
            $currentVersion = (int) $latestArr['rule_version'];
            if ($currentVersion !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'Segment version mismatch.');
            }

            $mode = (string) $latestArr['mode'];
            $newVersion = $currentVersion + 1;
            $newName = $name !== null ? trim($name) : (string) $latestArr['name'];
            $newRulesJson = $mode === 'rules'
                ? ($rule !== null ? json_encode($rule, JSON_THROW_ON_ERROR) : (string) $latestArr['rules'])
                : null;

            $row = $db->selectOne(<<<'SQL'
                INSERT INTO sales.segments (company_id, id, name, owner_id, mode, rules, rule_version)
                VALUES (?, ?, ?, ?, ?, ?::jsonb, ?)
                RETURNING id, name, owner_id, mode, rules, rule_version, created_at
                SQL, [
                    $companyId,
                    $id,
                    $newName,
                    (string) $latestArr['owner_id'],
                    $mode,
                    $newRulesJson,
                    $newVersion,
                ]);

            $memberCount = null;
            if ($mode === 'static') {
                $members = $staticContactIds;
                if ($members === null) {
                    $existingMembers = $db->select(<<<'SQL'
                        SELECT recipient_id
                        FROM sales.segment_members
                        WHERE company_id = ? AND segment_id = ? AND rule_version = ?
                        ORDER BY created_at ASC, id ASC
                        SQL, [$companyId, $id, $currentVersion]);
                    $members = array_map(static fn (object $m): string => (string) $m->recipient_id, $existingMembers);
                }
                if ($members !== []) {
                    $this->insertMembers($db, $companyId, $id, $newVersion, $members, $actorId);
                }
                $memberCount = count($members);
            }

            return $this->formatSegmentRow((array) $row, $memberCount);
        });
    }

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listSegments(?string $cursor = null, int $limit = 50): array
    {
        return $this->database->run(function () use ($cursor, $limit): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $limit = max(1, min(100, $limit));

            $sql = <<<'SQL'
                SELECT DISTINCT ON (id) id, name, owner_id, mode, rules, rule_version, created_at
                FROM sales.segments
                WHERE company_id = ? AND archived_at IS NULL
                SQL;
            $bindings = [$companyId];
            if ($cursor !== null && Str::isUuid($cursor)) {
                $sql .= ' AND id < ?';
                $bindings[] = strtolower($cursor);
            }
            $sql .= ' ORDER BY id DESC, rule_version DESC LIMIT ?';
            $bindings[] = $limit + 1;

            $rows = $db->select($sql, $bindings);
            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                array_pop($rows);
            }

            $items = array_map(fn (object $r): array => $this->formatSegmentRow((array) $r), $rows);
            $nextCursor = $hasMore && $items !== [] ? (string) $items[count($items) - 1]['id'] : null;

            return ['items' => $items, 'nextCursor' => $nextCursor];
        });
    }

    /**
     * @return ?array<string, mixed>
     */
    public function readSegment(string $segmentId, ?int $version = null): ?array
    {
        if (!Str::isUuid($segmentId)) {
            return null;
        }

        return $this->database->run(function () use ($segmentId, $version): ?array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $id = strtolower($segmentId);

            if ($version !== null) {
                $row = $db->selectOne(<<<'SQL'
                    SELECT id, name, owner_id, mode, rules, rule_version, created_at
                    FROM sales.segments
                    WHERE company_id = ? AND id = ? AND rule_version = ? AND archived_at IS NULL
                    SQL, [$companyId, $id, $version]);
            } else {
                $row = $db->selectOne(<<<'SQL'
                    SELECT id, name, owner_id, mode, rules, rule_version, created_at
                    FROM sales.segments
                    WHERE company_id = ? AND id = ? AND archived_at IS NULL
                    ORDER BY rule_version DESC
                    LIMIT 1
                    SQL, [$companyId, $id]);
            }

            if ($row === null) {
                return null;
            }
            $arr = (array) $row;
            $memberCount = null;
            if ((string) $arr['mode'] === 'static') {
                $memberCount = (int) ($db->scalar(<<<'SQL'
                    SELECT COUNT(*)
                    FROM sales.segment_members
                    WHERE company_id = ? AND segment_id = ? AND rule_version = ?
                    SQL, [$companyId, $id, (int) $arr['rule_version']], false) ?? 0);
            }

            return $this->formatSegmentRow($arr, $memberCount);
        });
    }

    /**
     * Fetch candidate contacts for a specific segment version along with their consent & suppression status.
     *
     * @return array{segment: array<string, mixed>, candidates: list<array<string, mixed>>}
     */
    public function fetchEvaluationCandidates(
        string $segmentId,
        int $version,
        string $channel,
        string $purpose,
        string $listId,
    ): array {
        return $this->database->run(function () use ($segmentId, $version, $channel, $purpose, $listId): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $id = strtolower($segmentId);
            $list = strtolower($listId);

            $segRow = $db->selectOne(<<<'SQL'
                SELECT id, name, owner_id, mode, rules, rule_version, created_at
                FROM sales.segments
                WHERE company_id = ? AND id = ? AND rule_version = ? AND archived_at IS NULL
                SQL, [$companyId, $id, $version]);

            if ($segRow === null) {
                throw SalesProblems::fromCode('segment_not_found', 404, 'Segment version not found.');
            }
            $seg = $this->formatSegmentRow((array) $segRow);

            if ($seg['mode'] === 'static') {
                $contacts = $db->select(<<<'SQL'
                    SELECT c.id, c.primary_email, c.primary_phone, c.owner_id, c.source_id
                    FROM sales.segment_members m
                    JOIN sales.contacts c
                      ON c.company_id = m.company_id AND c.id = m.recipient_id
                    WHERE m.company_id = ? AND m.segment_id = ? AND m.rule_version = ?
                      AND c.archived_at IS NULL AND c.merged_into_id IS NULL
                    ORDER BY m.created_at ASC, c.id ASC
                    SQL, [$companyId, $id, $version]);
            } else {
                $bindings = [$companyId];
                $whereSql = $this->compileRuleToSql($seg['rule'] ?? [], $companyId, $bindings);
                $contacts = $db->select(<<<SQL
                    SELECT c.id, c.primary_email, c.primary_phone, c.owner_id, c.source_id
                    FROM sales.contacts c
                    WHERE c.company_id = ?
                      AND c.archived_at IS NULL
                      AND c.merged_into_id IS NULL
                      AND ({$whereSql})
                    ORDER BY c.created_at ASC, c.id ASC
                    LIMIT 1000
                    SQL, $bindings);
            }

            $candidates = [];
            foreach ($contacts as $contact) {
                $recipientId = (string) $contact->id;
                $rawAddress = match ($channel) {
                    'email' => $contact->primary_email,
                    'sms', 'voice' => $contact->primary_phone,
                    'messenger' => $contact->primary_phone ?? $contact->primary_email,
                    default => null,
                };
                $normalized = is_string($rawAddress) ? strtolower(trim($rawAddress)) : '';
                $destKeyHex = $normalized !== '' ? hash('sha256', $normalized) : null;

                $suppression = $db->selectOne(<<<'SQL'
                    SELECT reason, lift_mode
                    FROM sales.marketing_suppressions
                    WHERE company_id = ? AND recipient_id = ? AND list_id = ?
                    SQL, [$companyId, $recipientId, $list]);

                $hasActiveConsent = $db->scalar(<<<'SQL'
                    SELECT EXISTS (
                        SELECT 1 FROM sales.marketing_consents
                        WHERE company_id = ? AND recipient_id = ? AND list_id = ? AND revoked_at IS NULL
                    )
                    SQL, [$companyId, $recipientId, $list], false) === true;

                $latestEvidence = null;
                if ($destKeyHex !== null) {
                    $evAction = $db->scalar(<<<'SQL'
                        SELECT action
                        FROM sales.consent_evidence
                        WHERE company_id = ? AND recipient_id = ? AND list_id = ?
                          AND channel = ? AND purpose = ?
                          AND destination_key = decode(?, 'hex')
                        ORDER BY revision DESC
                        LIMIT 1
                        SQL, [$companyId, $recipientId, $list, $channel, $purpose, $destKeyHex], false);
                    $latestEvidence = is_string($evAction) ? $evAction : null;
                }

                $candidates[] = [
                    'recipientId' => $recipientId,
                    'destinationKeyHex' => $destKeyHex,
                    'suppressionReason' => $suppression !== null ? (string) $suppression->reason : null,
                    'hasActiveConsent' => $hasActiveConsent,
                    'latestEvidenceAction' => $latestEvidence,
                ];
            }

            return ['segment' => $seg, 'candidates' => $candidates];
        });
    }

    /**
     * Resolve a contact's normalized destination hash for a channel.
     */
    public function resolveContactDestinationKeyHex(string $recipientId, string $channel): ?string
    {
        if (!Str::isUuid($recipientId)) {
            return null;
        }

        return $this->database->run(function () use ($recipientId, $channel): ?string {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $row = $db->selectOne(<<<'SQL'
                SELECT primary_email, primary_phone
                FROM sales.contacts
                WHERE company_id = ? AND id = ? AND archived_at IS NULL
                SQL, [$companyId, strtolower($recipientId)]);

            if ($row === null) {
                return null;
            }
            $raw = match ($channel) {
                'email' => $row->primary_email,
                'sms', 'voice' => $row->primary_phone,
                'messenger' => $row->primary_phone ?? $row->primary_email,
                default => null,
            };
            if (!is_string($raw) || trim($raw) === '') {
                return null;
            }

            return hash('sha256', strtolower(trim($raw)));
        });
    }

    /**
     * @param array<string, mixed> $node
     * @param list<mixed> $bindings
     */
    private function compileRuleToSql(array $node, string $companyId, array &$bindings): string
    {
        if (isset($node['logic'])) {
            $logic = strtoupper((string) $node['logic']) === 'OR' ? ' OR ' : ' AND ';
            $parts = [];
            foreach ((array) ($node['conditions'] ?? []) as $child) {
                $parts[] = '(' . $this->compileRuleToSql((array) $child, $companyId, $bindings) . ')';
            }

            return implode($logic, $parts);
        }

        $field = (string) ($node['field'] ?? '');
        $op = (string) ($node['op'] ?? '');
        $value = $node['value'] ?? null;

        return match ($field) {
            'contact.owner_id' => $this->compileColumnCondition('c.owner_id', $op, $value, $bindings),
            'contact.source_id' => $this->compileColumnCondition('c.source_id', $op, $value, $bindings),
            'contact.has_email' => $value ? "c.primary_email IS NOT NULL AND btrim(c.primary_email) <> ''" : "(c.primary_email IS NULL OR btrim(c.primary_email) = '')",
            'contact.has_phone' => $value ? "c.primary_phone IS NOT NULL AND btrim(c.primary_phone) <> ''" : "(c.primary_phone IS NULL OR btrim(c.primary_phone) = '')",
            'contact.created_at' => $this->compileColumnCondition('c.created_at', $op, $value, $bindings),
            'deal.owner_id' => $this->compileDealExists('d.owner_id', $op, $value, $companyId, $bindings),
            'deal.stage_id' => $this->compileDealExists('d.stage_id', $op, $value, $companyId, $bindings),
            'deal.amount_minor' => $this->compileDealExists('d.amount_minor', $op, $value, $companyId, $bindings),
            'lead.owner_id' => $this->compileLeadExists('l.owner_id', $op, $value, $companyId, $bindings),
            'lead.source_id' => $this->compileLeadExists('l.source_id', $op, $value, $companyId, $bindings),
            default => throw SalesProblems::fromCode('segment_field_not_allowed', 403, "Filter field '{$field}' is not allowed."),
        };
    }

    /** @param list<mixed> $bindings */
    private function compileColumnCondition(string $column, string $op, mixed $value, array &$bindings): string
    {
        return match ($op) {
            'eq' => (static function () use ($column, $value, &$bindings): string {
                $bindings[] = $value;
                return "{$column} = ?";
            })(),
            'neq' => (static function () use ($column, $value, &$bindings): string {
                $bindings[] = $value;
                return "{$column} IS DISTINCT FROM ?";
            })(),
            'gte' => (static function () use ($column, $value, &$bindings): string {
                $bindings[] = $value;
                return "{$column} >= ?";
            })(),
            'lte' => (static function () use ($column, $value, &$bindings): string {
                $bindings[] = $value;
                return "{$column} <= ?";
            })(),
            'exists' => $value ? "{$column} IS NOT NULL" : "{$column} IS NULL",
            'in' => (static function () use ($column, $value, &$bindings): string {
                $vals = is_array($value) ? array_values($value) : [$value];
                if ($vals === []) {
                    return 'FALSE';
                }
                $placeholders = implode(', ', array_fill(0, count($vals), '?'));
                foreach ($vals as $v) {
                    $bindings[] = $v;
                }
                return "{$column} IN ({$placeholders})";
            })(),
            default => throw SalesProblems::invalidInput("Unsupported operator '{$op}'."),
        };
    }

    /** @param list<mixed> $bindings */
    private function compileDealExists(string $column, string $op, mixed $value, string $companyId, array &$bindings): string
    {
        $bindings[] = $companyId;
        $cond = $this->compileColumnCondition($column, $op, $value, $bindings);

        return "EXISTS (SELECT 1 FROM crm.crm_deal_contacts dc JOIN crm.crm_deals d ON d.company_id = dc.company_id AND d.id = dc.crm_deal_id WHERE dc.company_id = ? AND dc.crm_contact_id = c.id AND d.archived_at IS NULL AND {$cond})";
    }

    /** @param list<mixed> $bindings */
    private function compileLeadExists(string $column, string $op, mixed $value, string $companyId, array &$bindings): string
    {
        $bindings[] = $companyId;
        $cond = $this->compileColumnCondition($column, $op, $value, $bindings);

        return "EXISTS (SELECT 1 FROM crm.crm_leads l WHERE l.company_id = ? AND l.converted_contact_id = c.id AND l.archived_at IS NULL AND {$cond})";
    }

    /** @param list<string> $contactIds */
    private function insertMembers(
        Connection $db,
        string $companyId,
        string $segmentId,
        int $ruleVersion,
        array $contactIds,
        string $addedBy,
    ): void {
        $unique = array_values(array_unique(array_map('strtolower', $contactIds)));
        foreach ($unique as $recipientId) {
            if (!Str::isUuid($recipientId)) {
                throw SalesProblems::invalidInput('Invalid contact UUID in staticContactIds.');
            }
            $db->statement(<<<'SQL'
                INSERT INTO sales.segment_members (company_id, segment_id, rule_version, recipient_id, added_by)
                VALUES (?, ?, ?, ?, ?)
                ON CONFLICT (company_id, segment_id, rule_version, recipient_id) DO NOTHING
                SQL, [$companyId, $segmentId, $ruleVersion, $recipientId, strtolower($addedBy)]);
        }
    }

    private function requireCompanyId(): string
    {
        $scope = $this->database->scope();
        if ($scope->scopeId === null || $scope->scopeMode->isSystem()) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Segments require a verified company scope.');
        }

        return $scope->scopeId;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatSegmentRow(array $row, ?int $memberCount = null): array
    {
        $rules = $row['rules'] ?? null;
        if (is_string($rules)) {
            $rules = json_decode($rules, true, 512, JSON_THROW_ON_ERROR);
        }

        $result = [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'ownerId' => (string) $row['owner_id'],
            'mode' => (string) $row['mode'],
            'rule' => $rules,
            'version' => (int) $row['rule_version'],
            'createdAt' => (string) $row['created_at'],
        ];
        if ($memberCount !== null) {
            $result['memberCount'] = $memberCount;
        }

        return $result;
    }
}
