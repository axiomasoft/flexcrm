<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Application\Actions\EvaluateSegmentAction;
use FlexCrm\Modules\Sales\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Sales\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Sales\Application\Dtos\EvaluateSegmentInput;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class DispatchCampaignRepository
{
    public const ALLOWED_CHANNELS = ['email', 'sms', 'messenger', 'voice'];
    public const MAX_DAILY_QUOTA = 10000;

    public function __construct(
        private ScopedDatabasePort $database,
        private EvaluateSegmentAction $segmentEvaluator,
        private MarketingConsentStore $consentStore,
        private MarketingConsentService $consentService,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function createCampaign(
        string $name,
        string $segmentId,
        int $segmentVersion,
        string $ownerId,
        string $listId,
        string $channel,
        string $purpose,
        ?string $templateRevisionId = null,
        ?string $scheduledAt = null,
    ): array {
        return $this->database->run(function () use (
            $name, $segmentId, $segmentVersion, $ownerId, $listId, $channel, $purpose, $templateRevisionId, $scheduledAt,
        ): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();

            $segmentExists = $db->scalar(
                'SELECT 1 FROM sales.segments WHERE company_id = ? AND id = ? AND rule_version = ?',
                [$companyId, strtolower($segmentId), $segmentVersion],
                false,
            );
            if ($segmentExists === null) {
                throw SalesProblems::fromCode('segment_not_found', 404, 'Referenced segment version was not found.');
            }

            $state = $templateRevisionId !== null ? 'ready' : 'draft';
            $campaignId = UuidV7::generate();
            $row = $db->selectOne(<<<'SQL'
                INSERT INTO sales.campaigns (
                    company_id, id, name, segment_id, segment_version, owner_id,
                    list_id, channel, purpose, template_revision_id, scheduled_at, state
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz, ?)
                RETURNING id, name, segment_id, segment_version, owner_id, list_id,
                          channel, purpose, template_revision_id, scheduled_at, state,
                          version, created_at, updated_at
                SQL, [
                    $companyId,
                    $campaignId,
                    trim($name),
                    strtolower($segmentId),
                    $segmentVersion,
                    strtolower($ownerId),
                    strtolower($listId),
                    $channel,
                    $purpose,
                    $templateRevisionId !== null ? strtolower($templateRevisionId) : null,
                    $scheduledAt,
                    $state,
                ]);

            return $this->formatCampaignRow((array) $row);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function updateCampaign(
        string $campaignId,
        int $expectedVersion,
        ?string $templateRevisionId = null,
        ?int $segmentVersion = null,
        ?string $scheduledAt = null,
        ?string $name = null,
    ): array {
        return $this->database->run(function () use (
            $campaignId, $expectedVersion, $templateRevisionId, $segmentVersion, $scheduledAt, $name,
        ): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $current = $this->loadCampaignRow($db, $companyId, $campaignId, forUpdate: true);
            if ($current === null) {
                throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
            }
            if ((int) $current['version'] !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'Campaign version mismatch.');
            }

            $nextSegmentVersion = $segmentVersion ?? (int) $current['segment_version'];
            if ($segmentVersion !== null) {
                $exists = $db->scalar(
                    'SELECT 1 FROM sales.segments WHERE company_id = ? AND id = ? AND rule_version = ?',
                    [$companyId, (string) $current['segment_id'], $nextSegmentVersion],
                    false,
                );
                if ($exists === null) {
                    throw SalesProblems::fromCode('segment_not_found', 404, 'Referenced segment version was not found.');
                }
            }

            $nextTemplate = $templateRevisionId !== null ? strtolower($templateRevisionId) : $current['template_revision_id'];
            $nextScheduledAt = $scheduledAt !== null ? $scheduledAt : $current['scheduled_at'];
            $nextName = $name !== null ? trim($name) : (string) $current['name'];
            $nextState = $current['state'] === 'archived'
                ? 'archived'
                : ($nextTemplate !== null ? 'ready' : 'draft');

            $row = $this->stateGuard->runGuarded('sales.campaign', ['sales.campaigns'], fn () => $db->selectOne(<<<'SQL'
                UPDATE sales.campaigns
                SET name = ?,
                    segment_version = ?,
                    template_revision_id = ?,
                    scheduled_at = ?::timestamptz,
                    state = ?,
                    version = version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND id = ? AND version = ?
                RETURNING id, name, segment_id, segment_version, owner_id, list_id,
                          channel, purpose, template_revision_id, scheduled_at, state,
                          version, created_at, updated_at
                SQL, [
                    $nextName,
                    $nextSegmentVersion,
                    $nextTemplate,
                    $nextScheduledAt,
                    $nextState,
                    $companyId,
                    strtolower($campaignId),
                    $expectedVersion,
                ]), $db);

            return $this->formatCampaignRow((array) $row);
        });
    }

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listCampaigns(?string $state = null, ?string $cursor = null, int $limit = 50): array
    {
        return $this->database->run(function () use ($state, $cursor, $limit): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $limit = max(1, min(100, $limit));

            $sql = <<<'SQL'
                SELECT id, name, segment_id, segment_version, owner_id, list_id,
                       channel, purpose, template_revision_id, scheduled_at, state,
                       version, created_at, updated_at
                FROM sales.campaigns
                WHERE company_id = ?
                SQL;
            $bindings = [$companyId];

            if ($state !== null && $state !== '') {
                $sql .= ' AND state = ?';
                $bindings[] = $state;
            }
            if ($cursor !== null && Str::isUuid($cursor)) {
                $sql .= ' AND id < ?';
                $bindings[] = strtolower($cursor);
            }
            $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT ?';
            $bindings[] = $limit + 1;

            $rows = $db->select($sql, $bindings);
            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(fn (object $r): array => $this->formatCampaignRow((array) $r), $rows);
            $nextCursor = $hasMore && $items !== [] ? (string) $items[count($items) - 1]['id'] : null;

            return ['items' => $items, 'nextCursor' => $nextCursor];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function readCampaign(string $campaignId): array
    {
        return $this->database->run(function () use ($campaignId): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $row = $this->loadCampaignRow($db, $companyId, $campaignId, forUpdate: false);
            if ($row === null) {
                throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
            }

            $runs = $db->select(<<<'SQL'
                SELECT id, segment_id, segment_version, encode(snapshot_digest, 'hex') AS snapshot_digest,
                       destination_key_version, scheduled_at, state, operation_id, version, created_at, updated_at
                FROM sales.campaign_runs
                WHERE company_id = ? AND campaign_id = ?
                ORDER BY created_at DESC, id DESC
                LIMIT 20
                SQL, [$companyId, strtolower($campaignId)]);

            $latestRun = $runs !== [] ? (array) $runs[0] : null;
            $counts = [
                'pending' => 0,
                'excluded' => 0,
                'accepted' => 0,
                'confirmed' => 0,
                'failed' => 0,
                'uncertain' => 0,
            ];
            if ($latestRun !== null) {
                $statRows = $db->select(<<<'SQL'
                    SELECT state, count(*)::int AS cnt
                    FROM sales.campaign_recipients
                    WHERE company_id = ? AND run_id = ?
                    GROUP BY state
                    SQL, [$companyId, (string) $latestRun['id']]);
                foreach ($statRows as $sr) {
                    $st = (string) $sr->state;
                    if (array_key_exists($st, $counts)) {
                        $counts[$st] = (int) $sr->cnt;
                    }
                }
            }

            $allowedActions = ['test'];
            if ($row['template_revision_id'] !== null && $row['state'] !== 'archived') {
                if ($latestRun === null || in_array((string) $latestRun['state'], ['finished', 'cancelled'], true)) {
                    $allowedActions[] = 'start';
                } elseif (in_array((string) $latestRun['state'], ['scheduled', 'running'], true)) {
                    $allowedActions[] = 'pause';
                    $allowedActions[] = 'cancel';
                } elseif ((string) $latestRun['state'] === 'paused') {
                    $allowedActions[] = 'resume';
                    $allowedActions[] = 'cancel';
                }
                if ($counts['failed'] > 0) {
                    $allowedActions[] = 'retry_failed';
                }
            }

            return [
                'campaign' => $this->formatCampaignRow($row),
                'runs' => array_map(static fn (object $r): array => [
                    'id' => (string) $r->id,
                    'segmentId' => (string) $r->segment_id,
                    'segmentVersion' => (int) $r->segment_version,
                    'snapshotDigest' => (string) $r->snapshot_digest,
                    'destinationKeyVersion' => (int) $r->destination_key_version,
                    'scheduledAt' => (string) $r->scheduled_at,
                    'state' => (string) $r->state,
                    'operationId' => (string) $r->operation_id,
                    'version' => (int) $r->version,
                    'createdAt' => (string) $r->created_at,
                ], $runs),
                'summary' => $counts,
                'operations' => array_map(static fn (object $r): array => [
                    'operationId' => (string) $r->operation_id,
                    'runId' => (string) $r->id,
                    'state' => (string) $r->state,
                ], $runs),
                'allowedActions' => $allowedActions,
            ];
        });
    }

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listDeliveries(
        string $campaignId,
        ?string $state = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        return $this->database->run(function () use ($campaignId, $state, $cursor, $limit): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $limit = max(1, min(200, $limit));

            $latestRunId = $db->scalar(<<<'SQL'
                SELECT id FROM sales.campaign_runs
                WHERE company_id = ? AND campaign_id = ?
                ORDER BY created_at DESC, id DESC
                LIMIT 1
                SQL, [$companyId, strtolower($campaignId)], false);

            if (!is_string($latestRunId)) {
                return ['items' => [], 'nextCursor' => null];
            }

            $sql = <<<'SQL'
                SELECT id, run_id, recipient_id, current_delivery_id, state, reason, checked_at, version, created_at, updated_at
                FROM sales.campaign_recipients
                WHERE company_id = ? AND run_id = ?
                SQL;
            $bindings = [$companyId, $latestRunId];

            if ($state !== null && $state !== '') {
                $mappedState = $state === 'queued' ? 'pending' : ($state === 'delivered' ? 'confirmed' : ($state === 'rejected' ? 'failed' : $state));
                $sql .= ' AND state = ?';
                $bindings[] = $mappedState;
            }
            if ($cursor !== null && Str::isUuid($cursor)) {
                $sql .= ' AND id > ?';
                $bindings[] = strtolower($cursor);
            }
            $sql .= ' ORDER BY id ASC LIMIT ?';
            $bindings[] = $limit + 1;

            $rows = $db->select($sql, $bindings);
            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = array_map(static fn (object $r): array => [
                'id' => (string) $r->id,
                'runId' => (string) $r->run_id,
                'recipientId' => (string) $r->recipient_id,
                'attemptId' => $r->current_delivery_id !== null ? (string) $r->current_delivery_id : null,
                'state' => (string) $r->state,
                'reason' => $r->reason !== null ? (string) $r->reason : null,
                'checkedAt' => $r->checked_at !== null ? (string) $r->checked_at : null,
                'version' => (int) $r->version,
            ], $rows);

            $nextCursor = $hasMore && $items !== [] ? (string) $items[count($items) - 1]['id'] : null;

            return ['items' => $items, 'nextCursor' => $nextCursor];
        });
    }

    /**
     * Freeze a campaign run and its recipients after verifying previewDigest and campaign version.
     *
     * @return array{run: array<string, mixed>, recipients: list<array<string, mixed>>, idempotentReplay: bool}
     */
    public function startRun(
        string $campaignId,
        int $expectedVersion,
        ?string $previewDigest,
        string $operationId,
    ): array {
        $campaign = $this->readCampaignBasic($campaignId);
        if ($campaign === null) {
            throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
        }
        if ($campaign['templateRevisionId'] === null) {
            throw SalesProblems::fromCode('template_required', 422, 'Campaign requires an approved template revision before start.');
        }
        if ($campaign['channel'] === 'sms') {
            throw SalesProblems::fromCode('sms_transport_closed', 422, 'Live SMS transport is closed; only local simulator preview is permitted.');
        }

        // Evaluate current segment audience to verify previewDigest
        $evaluation = $this->segmentEvaluator->execute(new EvaluateSegmentInput(
            segmentId: (string) $campaign['segmentId'],
            version: (int) $campaign['segmentVersion'],
            channel: (string) $campaign['channel'],
            purpose: (string) $campaign['purpose'],
            listId: (string) $campaign['listId'],
            cursor: null,
            limit: 500,
        ));

        if ($previewDigest !== null && $previewDigest !== '' && !hash_equals($evaluation['previewDigest'], $previewDigest)) {
            throw SalesProblems::fromCode(
                'preview_digest_mismatch',
                409,
                'Segment audience changed since preview. Re-evaluate and confirm the updated previewDigest.',
            );
        }

        return $this->database->run(function () use ($campaignId, $expectedVersion, $operationId, $evaluation): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();

            // Check idempotent replay by operation_id
            $existingRun = $db->selectOne(<<<'SQL'
                SELECT id, campaign_id, segment_id, segment_version, encode(snapshot_digest, 'hex') AS snapshot_digest,
                       destination_key_version, scheduled_at, state, operation_id, version, created_at
                FROM sales.campaign_runs
                WHERE company_id = ? AND operation_id = ?
                SQL, [$companyId, strtolower($operationId)]);

            if ($existingRun !== null) {
                $existingRecipients = $this->loadRunRecipients($db, $companyId, (string) $existingRun->id);
                return [
                    'run' => $this->formatRunRow((array) $existingRun),
                    'recipients' => $existingRecipients,
                    'idempotentReplay' => true,
                ];
            }

            $campaignRow = $this->loadCampaignRow($db, $companyId, $campaignId, forUpdate: true);
            if ($campaignRow === null) {
                throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
            }
            if ((int) $campaignRow['version'] !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'Campaign version mismatch.');
            }

            $runId = UuidV7::generate();
            $snapshotData = [
                'campaignId' => (string) $campaignRow['id'],
                'templateRevisionId' => (string) $campaignRow['template_revision_id'],
                'channel' => (string) $campaignRow['channel'],
                'purpose' => (string) $campaignRow['purpose'],
                'listId' => (string) $campaignRow['list_id'],
                'previewDigest' => $evaluation['previewDigest'],
                'receipt_events' => [],
            ];
            $snapshotJson = json_encode($snapshotData, JSON_THROW_ON_ERROR);
            $digestHex = hash('sha256', $snapshotJson);
            $scheduledAt = $campaignRow['scheduled_at'] ?? gmdate('Y-m-d\TH:i:s\Z');

            $runRow = $db->selectOne(<<<'SQL'
                INSERT INTO sales.campaign_runs (
                    company_id, id, campaign_id, segment_id, segment_version,
                    snapshot, snapshot_digest, destination_key_version,
                    scheduled_at, state, operation_id
                )
                VALUES (?, ?, ?, ?, ?, ?::jsonb, decode(?, 'hex'), 1, ?::timestamptz, 'running', ?)
                RETURNING id, campaign_id, segment_id, segment_version, encode(snapshot_digest, 'hex') AS snapshot_digest,
                          destination_key_version, scheduled_at, state, operation_id, version, created_at
                SQL, [
                    $companyId,
                    $runId,
                    (string) $campaignRow['id'],
                    (string) $campaignRow['segment_id'],
                    (int) $campaignRow['segment_version'],
                    $snapshotJson,
                    $digestHex,
                    $scheduledAt,
                    strtolower($operationId),
                ]);

            $seenDestKeys = [];
            $recipients = [];

            $allCandidates = [];
            foreach ($evaluation['eligible'] ?? [] as $el) {
                $allCandidates[] = [
                    'recipientId' => strtolower((string) $el['recipientId']),
                    'eligible' => true,
                    'reason' => null,
                ];
            }
            foreach ($evaluation['excluded'] ?? [] as $ex) {
                $allCandidates[] = [
                    'recipientId' => strtolower((string) $ex['recipientId']),
                    'eligible' => false,
                    'reason' => (string) ($ex['reason'] ?? 'excluded'),
                ];
            }

            foreach ($allCandidates as $candidate) {
                $recipientId = $candidate['recipientId'];
                $evidenceDestHex = $db->scalar(<<<'SQL'
                    SELECT encode(destination_key, 'hex')
                    FROM sales.consent_evidence
                    WHERE company_id = ? AND recipient_id = ? AND list_id = ?
                      AND channel = ? AND purpose = ?
                    ORDER BY revision DESC
                    LIMIT 1
                    SQL, [
                        $companyId,
                        $recipientId,
                        (string) $campaignRow['list_id'],
                        (string) $campaignRow['channel'],
                        (string) $campaignRow['purpose'],
                    ], false);
                $destKeyHex = is_string($evidenceDestHex) && strlen($evidenceDestHex) === 64
                    ? strtolower($evidenceDestHex)
                    : hash('sha256', $recipientId);
                if (isset($seenDestKeys[$destKeyHex])) {
                    continue;
                }
                $seenDestKeys[$destKeyHex] = true;

                $eligible = $candidate['eligible'];
                $reason = $eligible ? null : $this->normalizeReason((string) ($candidate['reason'] ?? 'ineligible'));
                $state = $eligible ? 'pending' : 'excluded';

                $recRow = $db->selectOne(<<<'SQL'
                    INSERT INTO sales.campaign_recipients (
                        company_id, run_id, recipient_id, destination_key, state, reason, checked_at
                    )
                    VALUES (?, ?, ?, decode(?, 'hex'), ?, ?, pg_catalog.clock_timestamp())
                    RETURNING id, run_id, recipient_id, encode(destination_key, 'hex') AS destination_key,
                              current_delivery_id, state, reason, checked_at, version
                    SQL, [
                        $companyId,
                        $runId,
                        $recipientId,
                        $destKeyHex,
                        $state,
                        $reason,
                    ]);

                $recipients[] = [
                    'id' => (string) $recRow->id,
                    'runId' => (string) $recRow->run_id,
                    'recipientId' => (string) $recRow->recipient_id,
                    'destinationKey' => (string) $recRow->destination_key,
                    'attemptId' => null,
                    'state' => (string) $recRow->state,
                    'reason' => $recRow->reason !== null ? (string) $recRow->reason : null,
                    'version' => (int) $recRow->version,
                ];
            }

            $db->update(<<<'SQL'
                UPDATE sales.campaigns
                SET version = version + 1, updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND id = ?
                SQL, [$companyId, (string) $campaignRow['id']]);

            return [
                'run' => $this->formatRunRow((array) $runRow),
                'recipients' => $recipients,
                'idempotentReplay' => false,
            ];
        });
    }

    /**
     * Transition run state (pause / resume / cancel) under lock.
     *
     * @return array<string, mixed>
     */
    public function transitionRunState(string $campaignId, int $expectedVersion, string $targetState): array
    {
        return $this->database->run(function () use ($campaignId, $expectedVersion, $targetState): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();
            $campaignRow = $this->loadCampaignRow($db, $companyId, $campaignId, forUpdate: true);
            if ($campaignRow === null) {
                throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
            }
            if ((int) $campaignRow['version'] !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'Campaign version mismatch.');
            }

            $run = $db->selectOne(<<<'SQL'
                SELECT id, state, version
                FROM sales.campaign_runs
                WHERE company_id = ? AND campaign_id = ?
                ORDER BY created_at DESC, id DESC
                LIMIT 1
                FOR UPDATE
                SQL, [$companyId, strtolower($campaignId)]);

            if ($run === null) {
                throw SalesProblems::fromCode('campaign_run_not_found', 404, 'No active run found for campaign.');
            }

            $currentState = (string) $run->state;
            $valid = match ($targetState) {
                'paused' => in_array($currentState, ['scheduled', 'running'], true),
                'running' => $currentState === 'paused',
                'cancelled' => in_array($currentState, ['scheduled', 'running', 'paused'], true),
                default => false,
            };
            if (!$valid) {
                throw SalesProblems::fromCode('invalid_run_transition', 409, "Cannot transition run from {$currentState} to {$targetState}.");
            }

            $updated = $this->stateGuard->runGuarded('sales.campaign_run', ['sales.campaign_runs'], fn () => $db->selectOne(<<<'SQL'
                UPDATE sales.campaign_runs
                SET state = ?, version = version + 1, updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND id = ?
                RETURNING id, campaign_id, segment_id, segment_version, encode(snapshot_digest, 'hex') AS snapshot_digest,
                          destination_key_version, scheduled_at, state, operation_id, version, created_at
                SQL, [$targetState, $companyId, (string) $run->id]), $db);

            $db->update(
                'UPDATE sales.campaigns SET version = version + 1, updated_at = pg_catalog.clock_timestamp() WHERE company_id = ? AND id = ?',
                [$companyId, strtolower($campaignId)],
            );

            $remainingPending = (int) ($db->scalar(
                "SELECT count(*) FROM sales.campaign_recipients WHERE company_id = ? AND run_id = ? AND state = 'pending'",
                [$companyId, (string) $run->id],
                false,
            ) ?? 0);

            return [
                'run' => $this->formatRunRow((array) $updated),
                'remainingPending' => $remainingPending,
            ];
        });
    }

    /**
     * Establish the admission point under the recipient lock right before external transport submission.
     * If unsubscribed/suppressed or run paused/cancelled before this point, cancels intent and excludes recipient.
     *
     * @return array{admitted: bool, reason: ?string, attemptId: ?string, runState: string}
     */
    public function admitDeliveryAttempt(
        string $runId,
        string $campaignRecipientId,
        string $deliveryId,
    ): array {
        return $this->database->run(function () use ($runId, $campaignRecipientId, $deliveryId): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();

            $run = $db->selectOne(<<<'SQL'
                SELECT r.id, r.state, r.snapshot, r.destination_key_version,
                       c.list_id, c.channel, c.purpose
                FROM sales.campaign_runs r
                JOIN sales.campaigns c ON c.company_id = r.company_id AND c.id = r.campaign_id
                WHERE r.company_id = ? AND r.id = ?
                SQL, [$companyId, strtolower($runId)]);

            if ($run === null) {
                throw SalesProblems::fromCode('campaign_run_not_found', 404, 'Campaign run not found.');
            }

            $runState = (string) $run->state;
            if (in_array($runState, ['paused', 'cancelled', 'finished'], true)) {
                return [
                    'admitted' => false,
                    'reason' => 'run_'.$runState,
                    'attemptId' => null,
                    'runState' => $runState,
                ];
            }

            $rec = $db->selectOne(<<<'SQL'
                SELECT id, recipient_id, encode(destination_key, 'hex') AS destination_key,
                       current_delivery_id, state
                FROM sales.campaign_recipients
                WHERE company_id = ? AND id = ? AND run_id = ?
                FOR UPDATE
                SQL, [$companyId, strtolower($campaignRecipientId), strtolower($runId)]);

            if ($rec === null) {
                throw SalesProblems::fromCode('campaign_recipient_not_found', 404, 'Campaign recipient not found.');
            }

            if ((string) $rec->state !== 'pending') {
                return [
                    'admitted' => false,
                    'reason' => 'already_'.(string) $rec->state,
                    'attemptId' => $rec->current_delivery_id !== null ? (string) $rec->current_delivery_id : null,
                    'runState' => $runState,
                ];
            }

            $recipientId = (string) $rec->recipient_id;
            $listId = (string) $run->list_id;

            // Lock recipient consent/suppression atomically at the admission point
            $this->consentStore->lockRecipient($db, $recipientId, $listId);

            $exclusionReason = $this->consentService->checkLiveEligibilityInTransaction(
                db: $db,
                recipientId: $recipientId,
                listId: $listId,
                channel: (string) $run->channel,
                purpose: (string) $run->purpose,
                destinationKeyHex: (string) $rec->destination_key,
                destinationKeyVersion: (int) $run->destination_key_version,
            );

            if ($exclusionReason !== null) {
                $this->consentStore->cancelDeliveryIntent($db, $deliveryId);
                $this->stateGuard->runGuarded('sales.campaign_recipient', ['sales.campaign_recipients'], fn () => $db->update(<<<'SQL'
                    UPDATE sales.campaign_recipients
                    SET state = 'excluded',
                        reason = ?,
                        checked_at = pg_catalog.clock_timestamp(),
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ?
                    SQL, [$this->normalizeReason($exclusionReason), $companyId, strtolower($campaignRecipientId)]), $db);

                return [
                    'admitted' => false,
                    'reason' => $this->normalizeReason($exclusionReason),
                    'attemptId' => null,
                    'runState' => $runState,
                ];
            }

            // Stage delivery intent & bind current_delivery_id
            $this->consentStore->stageDelivery($db, $recipientId, $listId, $deliveryId);

            $db->update(<<<'SQL'
                UPDATE sales.campaign_recipients
                SET current_delivery_id = ?,
                    checked_at = pg_catalog.clock_timestamp(),
                    version = version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND id = ?
                SQL, [strtolower($deliveryId), $companyId, strtolower($campaignRecipientId)]);

            return [
                'admitted' => true,
                'reason' => null,
                'attemptId' => strtolower($deliveryId),
                'runState' => $runState,
            ];
        });
    }

    /**
     * Record a transport or simulator receipt outcome for an attemptId.
     * Confirmed outcomes are terminal and are NEVER overwritten by late/duplicate/conflicting receipts.
     *
     * @return array<string, mixed>
     */
    public function recordOutcome(
        string $attemptId,
        string $outcome,
        ?string $eventId = null,
        ?string $occurredAt = null,
        ?string $reason = null,
    ): array {
        return $this->database->run(function () use ($attemptId, $outcome, $eventId, $occurredAt, $reason): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();

            $rec = $db->selectOne(<<<'SQL'
                SELECT id, run_id, recipient_id, current_delivery_id, state, reason, version
                FROM sales.campaign_recipients
                WHERE company_id = ? AND current_delivery_id = ?
                FOR UPDATE
                SQL, [$companyId, strtolower($attemptId)]);

            if ($rec === null) {
                throw SalesProblems::fromCode('delivery_attempt_not_found', 404, 'Delivery attempt not found.');
            }

            $mappedState = match ($outcome) {
                'delivered', 'confirmed' => 'confirmed',
                'accepted' => 'accepted',
                'rejected', 'failed' => 'failed',
                'uncertain' => 'uncertain',
                default => throw SalesProblems::invalidInput("Unsupported delivery outcome '{$outcome}'."),
            };

            $currentState = (string) $rec->state;
            $preservedConfirmed = false;

            if ($currentState === 'confirmed') {
                // Terminal state: late, duplicate, or conflicting outcomes never overwrite confirmed.
                $finalState = 'confirmed';
                $preservedConfirmed = true;
            } elseif ($currentState === 'accepted' && $mappedState === 'uncertain') {
                // Do not regress accepted to uncertain.
                $finalState = 'accepted';
            } else {
                $finalState = $mappedState;
                $this->stateGuard->runGuarded('sales.campaign_recipient', ['sales.campaign_recipients'], fn () => $db->update(<<<'SQL'
                    UPDATE sales.campaign_recipients
                    SET state = ?,
                        reason = COALESCE(?, reason),
                        checked_at = COALESCE(checked_at, pg_catalog.clock_timestamp()),
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ?
                    SQL, [
                        $finalState,
                        $reason !== null ? $this->normalizeReason($reason) : null,
                        $companyId,
                        (string) $rec->id,
                    ]), $db);
            }

            // Append-only receipt event log inside campaign_runs.snapshot['receipt_events']
            if ($eventId !== null) {
                $eventPayload = json_encode([
                    'eventId' => strtolower($eventId),
                    'attemptId' => strtolower($attemptId),
                    'outcome' => $outcome,
                    'appliedState' => $finalState,
                    'preservedConfirmed' => $preservedConfirmed,
                    'occurredAt' => $occurredAt ?? gmdate('Y-m-d\TH:i:s\Z'),
                ], JSON_THROW_ON_ERROR);

                $db->statement(<<<'SQL'
                    UPDATE sales.campaign_runs
                    SET snapshot = jsonb_set(
                        snapshot,
                        '{receipt_events}',
                        COALESCE(snapshot->'receipt_events', '[]'::jsonb) || ?::jsonb,
                        true
                    ),
                    updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ?
                      AND NOT EXISTS (
                          SELECT 1
                          FROM jsonb_array_elements(COALESCE(snapshot->'receipt_events', '[]'::jsonb)) elem
                          WHERE elem->>'eventId' = ?
                      )
                    SQL, [$eventPayload, $companyId, (string) $rec->run_id, strtolower($eventId)]);
            }

            return [
                'campaignRecipientId' => (string) $rec->id,
                'runId' => (string) $rec->run_id,
                'attemptId' => strtolower($attemptId),
                'state' => $finalState,
                'preservedConfirmed' => $preservedConfirmed,
                'eventId' => $eventId !== null ? strtolower($eventId) : null,
            ];
        });
    }

    /**
     * Prepare retry ONLY for recipients in confirmed 'failed' state.
     * Leaves 'uncertain', 'accepted', 'confirmed', and 'excluded' untouched.
     *
     * @param list<string> $failedAttemptIds
     * @return array{retried: list<array<string, mixed>>, skippedUncertain: int, excludedOnRecheck: int}
     */
    public function prepareRetryFailed(string $campaignId, int $expectedVersion, array $failedAttemptIds = []): array
    {
        return $this->database->run(function () use ($campaignId, $expectedVersion, $failedAttemptIds): array {
            $companyId = $this->requireCompanyId();
            $db = $this->database->connection();

            $campaignRow = $this->loadCampaignRow($db, $companyId, $campaignId, forUpdate: true);
            if ($campaignRow === null) {
                throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
            }
            if ((int) $campaignRow['version'] !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'Campaign version mismatch.');
            }

            $run = $db->selectOne(<<<'SQL'
                SELECT id, destination_key_version
                FROM sales.campaign_runs
                WHERE company_id = ? AND campaign_id = ?
                ORDER BY created_at DESC, id DESC
                LIMIT 1
                FOR UPDATE
                SQL, [$companyId, strtolower($campaignId)]);

            if ($run === null) {
                throw SalesProblems::fromCode('campaign_run_not_found', 404, 'Campaign run not found.');
            }

            $skippedUncertain = (int) ($db->scalar(
                "SELECT count(*) FROM sales.campaign_recipients WHERE company_id = ? AND run_id = ? AND state = 'uncertain'",
                [$companyId, (string) $run->id],
                false,
            ) ?? 0);

            $sql = <<<'SQL'
                SELECT id, recipient_id, encode(destination_key, 'hex') AS destination_key, current_delivery_id
                FROM sales.campaign_recipients
                WHERE company_id = ? AND run_id = ? AND state = 'failed'
                SQL;
            $bindings = [$companyId, (string) $run->id];
            if ($failedAttemptIds !== []) {
                $placeholders = implode(',', array_fill(0, count($failedAttemptIds), '?'));
                $sql .= " AND current_delivery_id IN ({$placeholders})";
                foreach ($failedAttemptIds as $aid) {
                    $bindings[] = strtolower($aid);
                }
            }
            $sql .= ' FOR UPDATE';

            $failedRows = $db->select($sql, $bindings);
            $retried = [];
            $excludedOnRecheck = 0;

            foreach ($failedRows as $fr) {
                $recipientId = (string) $fr->recipient_id;
                $this->consentStore->lockRecipient($db, $recipientId, (string) $campaignRow['list_id']);
                $exclusion = $this->consentService->checkLiveEligibilityInTransaction(
                    db: $db,
                    recipientId: $recipientId,
                    listId: (string) $campaignRow['list_id'],
                    channel: (string) $campaignRow['channel'],
                    purpose: (string) $campaignRow['purpose'],
                    destinationKeyHex: (string) $fr->destination_key,
                    destinationKeyVersion: (int) $run->destination_key_version,
                );

                if ($exclusion !== null) {
                    $excludedOnRecheck++;
                    $this->stateGuard->runGuarded('sales.campaign_recipient', ['sales.campaign_recipients'], fn () => $db->update(<<<'SQL'
                        UPDATE sales.campaign_recipients
                        SET state = 'excluded', reason = ?, checked_at = pg_catalog.clock_timestamp(),
                            version = version + 1, updated_at = pg_catalog.clock_timestamp()
                        WHERE company_id = ? AND id = ?
                        SQL, [$this->normalizeReason($exclusion), $companyId, (string) $fr->id]), $db);
                    continue;
                }

                $this->stateGuard->runGuarded('sales.campaign_recipient', ['sales.campaign_recipients'], fn () => $db->update(<<<'SQL'
                    UPDATE sales.campaign_recipients
                    SET state = 'pending',
                        current_delivery_id = NULL,
                        reason = NULL,
                        checked_at = pg_catalog.clock_timestamp(),
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ?
                    SQL, [$companyId, (string) $fr->id]), $db);

                $retried[] = [
                    'id' => (string) $fr->id,
                    'runId' => (string) $run->id,
                    'recipientId' => $recipientId,
                ];
            }

            $db->update(
                'UPDATE sales.campaigns SET version = version + 1, updated_at = pg_catalog.clock_timestamp() WHERE company_id = ? AND id = ?',
                [$companyId, strtolower($campaignId)],
            );

            return [
                'retried' => $retried,
                'skippedUncertain' => $skippedUncertain,
                'excludedOnRecheck' => $excludedOnRecheck,
            ];
        });
    }

    /**
     * @return ?array<string, mixed>
     */
    public function readCampaignBasic(string $campaignId): ?array
    {
        return $this->database->run(function () use ($campaignId): ?array {
            $companyId = $this->requireCompanyId();
            $row = $this->loadCampaignRow($this->database->connection(), $companyId, $campaignId, forUpdate: false);

            return $row !== null ? $this->formatCampaignRow($row) : null;
        });
    }

    /**
     * @return ?array<string, mixed>
     */
    private function loadCampaignRow(Connection $db, string $companyId, string $campaignId, bool $forUpdate): ?array
    {
        $sql = <<<'SQL'
            SELECT id, name, segment_id, segment_version, owner_id, list_id,
                   channel, purpose, template_revision_id, scheduled_at, state,
                   version, created_at, updated_at
            FROM sales.campaigns
            WHERE company_id = ? AND id = ?
            SQL;
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $db->selectOne($sql, [$companyId, strtolower($campaignId)]);

        return $row !== null ? (array) $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRunRecipients(Connection $db, string $companyId, string $runId): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT id, run_id, recipient_id, encode(destination_key, 'hex') AS destination_key,
                   current_delivery_id, state, reason, checked_at, version
            FROM sales.campaign_recipients
            WHERE company_id = ? AND run_id = ?
            ORDER BY id ASC
            SQL, [$companyId, strtolower($runId)]);

        return array_map(static fn (object $r): array => [
            'id' => (string) $r->id,
            'runId' => (string) $r->run_id,
            'recipientId' => (string) $r->recipient_id,
            'destinationKey' => (string) $r->destination_key,
            'attemptId' => $r->current_delivery_id !== null ? (string) $r->current_delivery_id : null,
            'state' => (string) $r->state,
            'reason' => $r->reason !== null ? (string) $r->reason : null,
            'version' => (int) $r->version,
        ], $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatCampaignRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'segmentId' => (string) $row['segment_id'],
            'segmentVersion' => (int) $row['segment_version'],
            'ownerId' => (string) $row['owner_id'],
            'listId' => (string) $row['list_id'],
            'channel' => (string) $row['channel'],
            'purpose' => (string) $row['purpose'],
            'templateRevisionId' => $row['template_revision_id'] !== null ? (string) $row['template_revision_id'] : null,
            'scheduledAt' => $row['scheduled_at'] !== null ? (string) $row['scheduled_at'] : null,
            'state' => (string) $row['state'],
            'version' => (int) $row['version'],
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRunRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'campaignId' => (string) $row['campaign_id'],
            'segmentId' => (string) $row['segment_id'],
            'segmentVersion' => (int) $row['segment_version'],
            'snapshotDigest' => (string) $row['snapshot_digest'],
            'destinationKeyVersion' => (int) $row['destination_key_version'],
            'scheduledAt' => (string) $row['scheduled_at'],
            'state' => (string) $row['state'],
            'operationId' => (string) $row['operation_id'],
            'version' => (int) $row['version'],
            'createdAt' => (string) $row['created_at'],
        ];
    }

    private function normalizeReason(string $reason): string
    {
        $clean = strtolower(preg_replace('/[^a-z0-9_.-]+/i', '_', $reason) ?? 'excluded');
        if ($clean === '' || !preg_match('/\A[a-z]/', $clean)) {
            $clean = 'r_'.$clean;
        }

        return substr($clean, 0, 64);
    }

    private function requireCompanyId(): string
    {
        $scope = $this->database->scope();
        if ($scope->scopeId === null || $scope->scopeMode->isSystem()) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Campaign operations require a verified company scope.');
        }

        return $scope->scopeId;
    }
}
