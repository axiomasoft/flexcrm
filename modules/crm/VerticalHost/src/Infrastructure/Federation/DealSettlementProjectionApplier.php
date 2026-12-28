<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Database\ConnectionInterface;
use JsonException;
use Throwable;

/**
 * Isolated deal settlement projection applier & reader (`C62a`, `C62b`, `C62c`, `Z301`, `Z303`, `Z304`).
 *
 * Consumes the C61a/b/c subscription contract (`aifina@ece8a7f4df4174e5fbaf1c629191f3b3c248c3ed`):
 * - Stream strictly pinned to `deal_settlement_projection_v1` (legacy `account_62_receivables` rejected with 422).
 * - Reader version strictly checked against `minReaderVersion` (`1.0`; older N-1 returns 426).
 * - Stores permitted minimum of status and integer minor-unit sums in dedicated tables separate
 *   from `integration.aifina_entity_links` and `integration.aifina_export_cursors`; never stores tokens.
 * - Atomically commits each page, event ledger entries, and cursor/watermark inside one DB transaction (`S04`).
 * - Verifies `eventId`, `prevEventId` chain, `bodyDigest`, `rowKey`, `currency`, scope, epochs, and generations.
 *   Never uses `settlementVersion` (`r11`/`r12`/`r13`) labels for cursor arithmetic.
 * - Idempotent replay (identical `eventId` + `bodyDigest`) yields zero duplicate effects.
 * - Gap, body conflict, currency mismatch, or repeated cursor stops cursor movement and withdraws freshness.
 * - `TOMBSTONE_ACCESS_REVOKED` deletes the hidden row and clears `complete` / `totalsByCurrency`.
 * - Staging copies are published only after parity check against an independent direct reading.
 */
final readonly class DealSettlementProjectionApplier
{
    public const string CONTRACT_VERSION = '1';
    public const string SCHEMA_VERSION = '1.0';
    public const string STREAM_CODE = 'deal_settlement_projection_v1';
    public const string MIN_READER_VERSION = '1.0';
    public const string ROLLBACK_FALLBACK = 'settlement.snapshot.v2';

    private const string ENVELOPE_SNAPSHOT_PAGE = 'subscription_snapshot_page';
    private const string ENVELOPE_CHANGE_PAGE = 'subscription_change_page';
    private const string UUIDV7_REGEX = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const string ORG_ID_REGEX = '/\Aorg_[0-9A-HJKMNP-TV-Z]{26}\z/';
    private const string SUB_ID_REGEX = '/\Asub_[0-9A-HJKMNP-TV-Z]{26}\z/';
    private const string PREFIXED_ID_REGEX = '/\A[a-z]{2,6}_[0-9A-HJKMNP-TV-Z]{26}\z/';
    private const string SHA256_REF_REGEX = '/\Asha256:[0-9a-f]{64}\z/';
    private const string CURRENCY_REGEX = '/\A[A-Z]{3}\z/';
    private const string MINOR_REGEX = '/\A-?(0|[1-9][0-9]*)\z/';
    private const string SETTLEMENT_VERSION_REGEX = '/\Ar[0-9]+\z/';
    private const string DOC_REVISION_REGEX = '/\A[1-9][0-9]*\z/';
    private const string WAL_LSN_REGEX = '/\A[0-9A-Fa-f]+\/[0-9A-Fa-f]+\z/';
    private const string UTC_ISO_REGEX = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/';

    /** @var list<string> */
    private const array FORBIDDEN_TOKEN_KEYS = [
        'token',
        'accessToken',
        'access_token',
        'bearer',
        'authorization',
        'siblingToken',
        'refreshToken',
        'refresh_token',
        'sessionId',
        'session_id',
        'cookie',
    ];

    /** @var list<string> */
    private const array ALLOWED_DOC_STATUSES = ['DRAFT', 'POSTED', 'CANCELLED'];

    /** @var list<string> */
    private const array ALLOWED_SETTLEMENT_STATES = [
        'UNPAID',
        'PARTIAL',
        'PAID',
        'RECONCILIATION_REQUIRED',
        'NO_OPEN_ITEM',
        'PENDING_CONFIRMATION',
        'DISPUTED',
    ];

    /** @var list<string> */
    private const array ALLOWED_OP_KINDS = ['UPSERT', 'DELETE', 'TOMBSTONE_ACCESS_REVOKED', 'RESET_REQUIRED'];

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    /**
     * Starts an isolated staging projection build alongside any published copy.
     *
     * @param array{
     *   accountId: string,
     *   companyId: string,
     *   tenantId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   subscriptionId: string,
     *   subscriptionVersion: int,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   sourceOriginLineageId: string,
     *   sourceLineageId: string,
     *   sourceDbWriterEpoch: int,
     *   consumerRestoreGeneration: int,
     *   readerVersion?: string,
     *   appGrantEpoch?: int,
     *   expiresAtUtc?: ?string
     * } $scope
     * @return array{buildId: string, state: string}
     */
    #[\NoDiscard]
    public function beginStagingBuild(string $buildId, array $scope): array
    {
        $this->assertUuidV7($buildId, 'buildId');
        $this->assertUuidV7($scope['accountId'], 'accountId');
        $this->assertUuidV7($scope['companyId'], 'companyId');
        $readerVersion = $scope['readerVersion'] ?? self::MIN_READER_VERSION;
        $this->assertReaderCompatible($readerVersion, self::MIN_READER_VERSION);

        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_projection_begin_build_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
            [
                $buildId,
                $scope['accountId'],
                $scope['companyId'],
                self::STREAM_CODE,
                $scope['tenantId'],
                $scope['orgId'],
                $scope['externalSystem'],
                $scope['role'],
                $scope['directionScope'],
                $scope['subscriptionId'],
                $scope['subscriptionVersion'],
                $scope['policyEpoch'],
                $scope['permissionVersion'],
                $scope['mappingVersion'],
                $scope['assignmentEpoch'],
                $scope['sourceOriginLineageId'],
                $scope['sourceLineageId'],
                $scope['sourceDbWriterEpoch'],
                $scope['consumerRestoreGeneration'],
                $readerVersion,
                $nowIso,
            ],
        );

        if (array_key_exists('appGrantEpoch', $scope) || array_key_exists('expiresAtUtc', $scope)) {
            $appGrantEpoch = $scope['appGrantEpoch'] ?? 1;
            $expiresAtUtc = $scope['expiresAtUtc'] ?? null;
            $_ = $this->bindBuildSecurity(
                $buildId,
                $scope['accountId'],
                $scope['companyId'],
                $appGrantEpoch,
                $expiresAtUtc,
            );
        }

        $first = $rows !== [] ? (array) $rows[0] : [];

        return [
            'buildId' => (string) ($first['build_id'] ?? $buildId),
            'state' => (string) ($first['state'] ?? 'staging'),
        ];
    }

    /**
     * Binds `app_grant_epoch` and optional TTL deadline `T` (`expiresAtUtc`) onto an active staging
     * build while verifying it does not fall below the scope's monotonic revocation floor (`C62c`).
     *
     * @return array{buildId: string, appGrantEpoch: int, expiresAtUtc: ?string, state: string}
     */
    #[\NoDiscard]
    public function bindBuildSecurity(
        string $buildId,
        string $accountId,
        string $companyId,
        int $appGrantEpoch,
        ?string $expiresAtUtc = null,
    ): array {
        $this->assertUuidV7($buildId, 'buildId');
        $this->assertUuidV7($accountId, 'accountId');
        $this->assertUuidV7($companyId, 'companyId');
        if ($appGrantEpoch < 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'appGrantEpoch must be >= 1.');
        }
        if ($expiresAtUtc !== null && preg_match(self::UTC_ISO_REGEX, $expiresAtUtc) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'expiresAtUtc must be UTC ISO-8601 format.');
        }

        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        try {
            $res = $this->db->select(
                'SELECT * FROM integration.aifina_projection_bind_build_security_v1(?::uuid, ?::uuid, ?::uuid, ?, ?::timestamptz, ?::timestamptz)',
                [$buildId, $accountId, $companyId, $appGrantEpoch, $expiresAtUtc, $nowIso],
            );
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, []);
        }

        $first = $res !== [] ? (array) $res[0] : [];

        return [
            'buildId' => (string) ($first['build_id'] ?? $buildId),
            'appGrantEpoch' => (int) ($first['app_grant_epoch'] ?? $appGrantEpoch),
            'expiresAtUtc' => isset($first['expires_at']) && is_string($first['expires_at']) ? $first['expires_at'] : $expiresAtUtc,
            'state' => (string) ($first['state'] ?? 'staging'),
        ];
    }

    /**
     * Validates a C61a `subscription_snapshot_page` payload and atomically commits rows + watermark + cursor.
     *
     * @param array<string, mixed> $expectedScope
     * @param ?Closure(): void $beforeCommitFault Test hook invoked inside tx before commit (for crash-before-commit verification)
     * @return array{appliedRows: int, complete: bool, lastCursor: ?string, rollbackSupportedTo: string}
     */
    #[\NoDiscard]
    public function applySnapshotPage(
        string $rawJson,
        array $expectedScope,
        string $buildId,
        ?Closure $beforeCommitFault = null,
    ): array {
        $payload = $this->decodeAndValidateCommonEnvelope($rawJson, self::ENVELOPE_SNAPSHOT_PAGE, $expectedScope);

        $snapshotToken = $this->requireNonEmptyString($payload, 'snapshotToken', 16, 128);
        $settlementVersion = $this->requireRegexString($payload, 'settlementVersion', self::SETTLEMENT_VERSION_REGEX);
        $sourceTimeUtc = $this->requireRegexString($payload, 'sourceTimeUtc', self::UTC_ISO_REGEX);
        $complete = $this->requireBool($payload, 'complete');
        $watermark = $this->validateWatermark($payload['watermark'] ?? null);
        $nextPageCursor = $this->optionalNullableString($payload, 'nextPageCursor', 16, 1024);

        $rawRows = $payload['rows'] ?? null;
        if (! is_array($rawRows) || ! array_is_list($rawRows) || count($rawRows) > 50) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Snapshot rows must be a list of at most 50 items.', $this->scopeAuditContext($expectedScope));
        }

        $validatedRows = [];
        $seenRowKeys = [];
        $seenInvoiceIds = [];
        foreach ($rawRows as $rawRow) {
            $row = $this->validateProjectionRow($rawRow, (string) $payload['orgId']);
            if (isset($seenRowKeys[$row['rowKey']])) {
                throw $this->problem(409, 'aifina.subscription.body_conflict', 'Duplicate rowKey in snapshot page: '.$row['rowKey'], $this->scopeAuditContext($expectedScope));
            }
            $invKey = $row['dealUuid'].':'.$row['invoiceId'];
            if (isset($seenInvoiceIds[$invKey]) && $seenInvoiceIds[$invKey] !== $row['currency']) {
                throw $this->problem(409, 'aifina.subscription.body_conflict', 'Conflicting currency for invoice '.$row['invoiceId'], $this->scopeAuditContext($expectedScope));
            }
            $seenRowKeys[$row['rowKey']] = true;
            $seenInvoiceIds[$invKey] = $row['currency'];
            $validatedRows[] = $row;
        }

        if ($complete && $nextPageCursor === null && array_key_exists('totalsByCurrency', $payload)) {
            if ($payload['totalsByCurrency'] === null) {
                throw $this->problem(409, 'aifina.subscription.reconciliation_required', 'Complete snapshot page must provide totalsByCurrency.', $this->scopeAuditContext($expectedScope));
            }
        }
        if (! $complete && ($payload['totalsByCurrency'] ?? null) !== null) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', 'Incomplete snapshot page must have null totalsByCurrency.', $this->scopeAuditContext($expectedScope));
        }

        $accountId = (string) $expectedScope['accountId'];
        $companyId = (string) $expectedScope['companyId'];
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $rowsJson = $this->canonicalizer->canonicalizeValue($validatedRows, true);

        try {
            /** @var array{appliedRows: int, complete: bool, lastCursor: ?string, rollbackSupportedTo: string} */
            return $this->db->transaction(function () use (
                $buildId,
                $accountId,
                $companyId,
                $snapshotToken,
                $watermark,
                $settlementVersion,
                $sourceTimeUtc,
                $complete,
                $nextPageCursor,
                $rowsJson,
                $nowIso,
                $beforeCommitFault,
            ): array {
                $res = $this->db->select(
                    'SELECT * FROM integration.aifina_projection_apply_snapshot_page_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?::timestamptz, ?::boolean, ?, ?::jsonb, ?::timestamptz)',
                    [
                        $buildId,
                        $accountId,
                        $companyId,
                        $snapshotToken,
                        $watermark['commitSeq'],
                        $watermark['tieBreakerId'],
                        $watermark['walLsn'],
                        $watermark['snapshotTxId'],
                        $settlementVersion,
                        $sourceTimeUtc,
                        $complete ? 'true' : 'false',
                        $nextPageCursor,
                        $rowsJson,
                        $nowIso,
                    ],
                );
                if ($beforeCommitFault !== null) {
                    $beforeCommitFault();
                }

                $first = $res !== [] ? (array) $res[0] : [];

                return [
                    'appliedRows' => (int) ($first['applied_rows'] ?? 0),
                    'complete' => (bool) ($first['complete'] ?? false),
                    'lastCursor' => isset($first['last_cursor']) && is_string($first['last_cursor']) ? $first['last_cursor'] : null,
                    'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                ];
            });
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, $expectedScope);
        }
    }

    /**
     * Validates a C61a `subscription_change_page` payload and atomically commits rows, event ledger,
     * and cursor position. Stops cursor on gap, conflicting body, currency mismatch, or RESET_REQUIRED.
     *
     * @param array<string, mixed> $expectedScope
     * @param ?Closure(): void $beforeCommitFault Test hook invoked inside tx before commit
     * @return array{
     *   appliedCount: int,
     *   replayedCount: int,
     *   deletedCount: int,
     *   complete: bool,
     *   lastEventId: ?string,
     *   lastCursor: ?string,
     *   rollbackSupportedTo: string
     * }
     */
    #[\NoDiscard]
    public function applyChangePage(
        string $rawJson,
        array $expectedScope,
        string $buildId,
        ?Closure $beforeCommitFault = null,
    ): array {
        $payload = $this->decodeAndValidateCommonEnvelope($rawJson, self::ENVELOPE_CHANGE_PAGE, $expectedScope);

        if (($payload['subscriptionActive'] ?? null) !== true) {
            throw $this->problem(
                403,
                'aifina.subscription.inactive',
                'Subscription is inactive or revoked; cursor stopped.',
                $this->scopeAuditContext($expectedScope),
            );
        }

        $fromWatermark = $this->validateWatermark($payload['fromWatermark'] ?? null);
        $toWatermark = $this->validateWatermark($payload['toWatermark'] ?? null);
        $hasMore = $this->requireBool($payload, 'hasMore');
        $nextCursor = $this->optionalNullableString($payload, 'nextCursor', 16, 1024);

        $rawEvents = $payload['events'] ?? null;
        if (! is_array($rawEvents) || ! array_is_list($rawEvents) || count($rawEvents) > 50) {
            throw $this->problem(
                422,
                'aifina.subscription.body_conflict',
                'Change page events must be a list of at most 50 items.',
                $this->scopeAuditContext($expectedScope),
            );
        }

        $orgId = (string) $payload['orgId'];
        $validatedEvents = [];
        $sawTombstone = false;
        foreach ($rawEvents as $rawEvt) {
            $evt = $this->validateChangeEvent($rawEvt, $orgId);
            if ($evt['opKind'] === 'TOMBSTONE_ACCESS_REVOKED') {
                $sawTombstone = true;
            }
            $validatedEvents[] = $evt;
        }

        $envelopeComplete = array_key_exists('complete', $payload) ? $this->requireBool($payload, 'complete') : (! $hasMore);
        $pageComplete = $envelopeComplete && ! $hasMore && ! $sawTombstone;

        $accountId = (string) $expectedScope['accountId'];
        $companyId = (string) $expectedScope['companyId'];
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $eventsJson = $this->canonicalizer->canonicalizeValue($validatedEvents, true);

        try {
            /** @var array{appliedCount: int, replayedCount: int, deletedCount: int, complete: bool, lastEventId: ?string, lastCursor: ?string, rollbackSupportedTo: string} */
            return $this->db->transaction(function () use (
                $buildId,
                $accountId,
                $companyId,
                $fromWatermark,
                $toWatermark,
                $nextCursor,
                $pageComplete,
                $eventsJson,
                $nowIso,
                $beforeCommitFault,
            ): array {
                $res = $this->db->select(
                    'SELECT * FROM integration.aifina_projection_apply_change_page_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?::boolean, ?::jsonb, ?::timestamptz)',
                    [
                        $buildId,
                        $accountId,
                        $companyId,
                        $fromWatermark['commitSeq'],
                        $toWatermark['commitSeq'],
                        $toWatermark['tieBreakerId'],
                        $toWatermark['walLsn'],
                        $toWatermark['snapshotTxId'],
                        $nextCursor,
                        $pageComplete ? 'true' : 'false',
                        $eventsJson,
                        $nowIso,
                    ],
                );
                if ($beforeCommitFault !== null) {
                    $beforeCommitFault();
                }

                $first = $res !== [] ? (array) $res[0] : [];

                return [
                    'appliedCount' => (int) ($first['applied_count'] ?? 0),
                    'replayedCount' => (int) ($first['replayed_count'] ?? 0),
                    'deletedCount' => (int) ($first['deleted_count'] ?? 0),
                    'complete' => (bool) ($first['complete'] ?? false),
                    'lastEventId' => isset($first['last_event_id']) && is_string($first['last_event_id']) ? $first['last_event_id'] : null,
                    'lastCursor' => isset($first['last_cursor']) && is_string($first['last_cursor']) ? $first['last_cursor'] : null,
                    'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                ];
            });
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, $expectedScope);
        }
    }

    /**
     * Verifies staging projection parity against an independent direct reading at the same position,
     * then atomically promotes it to `published`.
     *
     * Delegates to {@see verifyAndPublishBuildStrict()} so both publication entry points enforce
     * live epochs, assignment epoch, restore generations, `builds.settlement_version` parity,
     * fail-closed read permissions, and single-transaction `FOR UPDATE NOWAIT` switchover.
     *
     * @param array<string, mixed> $expectedScope
     * @param list<array<string, mixed>> $independentRows
     * @return array{buildId: string, state: string, totalsByCurrency: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function verifyAndPublishBuild(
        string $buildId,
        array $expectedScope,
        array $independentRows,
        string $independentSettlementVersion,
        bool $complete,
    ): array {
        if (! array_key_exists('appGrantEpoch', $expectedScope)) {
            $expectedScope['appGrantEpoch'] = 1;
        }

        return $this->verifyAndPublishBuildStrict(
            $buildId,
            $expectedScope,
            $independentRows,
            $independentSettlementVersion,
            $complete,
        );
    }

    /**
     * Strict switchover publication (`C62b`/`C62c`): atomically acquires `FOR UPDATE NOWAIT` on the
     * staging build inside one DB transaction, validates live policy/permission/mapping/assignment/
     * appGrant epochs, both source/consumer generations, TTL deadline `T`, revocation floor, absence
     * of tombstoned rows, `builds.settlement_version === $independentSettlementVersion`, and full
     * row-key/field/currency/total parity against the independent direct reading before committing.
     * Any mismatch rolls back the entire transaction (`publishedEffects=0`).
     *
     * @param array<string, mixed> $liveScope
     * @param list<array<string, mixed>> $independentRows
     * @return array{buildId: string, state: string, totalsByCurrency: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function verifyAndPublishBuildStrict(
        string $buildId,
        array $liveScope,
        array $independentRows,
        string $independentSettlementVersion,
        bool $complete,
    ): array {
        $auditCtx = $this->scopeAuditContext($liveScope, [
            'independentSettlementVersion' => $independentSettlementVersion,
        ]);

        if (! $complete) {
            throw $this->problem(
                409,
                'aifina.subscription.reconciliation_required',
                'Cannot publish incomplete projection build.',
                array_merge($auditCtx, ['mismatchKind' => 'incomplete_build']),
            );
        }

        if (
            $liveScope === []
            || ! isset(
                $liveScope['accountId'],
                $liveScope['companyId'],
                $liveScope['orgId'],
                $liveScope['externalSystem'],
                $liveScope['role'],
                $liveScope['directionScope'],
            )
        ) {
            throw $this->problem(
                422,
                'aifina.subscription.body_conflict',
                'Missing required scope binding.',
                $auditCtx,
            );
        }

        if (($liveScope['hasDocPrimaryRead'] ?? false) !== true || ($liveScope['accessRevoked'] ?? false) === true) {
            throw $this->problem(
                403,
                'aifina.subscription.inactive',
                'Read permission revoked or absent; staging build publication stopped.',
                array_merge($auditCtx, ['mismatchKind' => 'permission_revoked']),
            );
        }

        if (preg_match(self::SETTLEMENT_VERSION_REGEX, $independentSettlementVersion) !== 1) {
            throw $this->problem(
                422,
                'aifina.subscription.body_conflict',
                'independentSettlementVersion does not match required format.',
                $auditCtx,
            );
        }

        $accountId = (string) $liveScope['accountId'];
        $companyId = (string) $liveScope['companyId'];
        $orgId = (string) $liveScope['orgId'];
        $externalSystem = (string) $liveScope['externalSystem'];
        $role = (string) $liveScope['role'];
        $directionScope = (string) $liveScope['directionScope'];
        $policyEpoch = (int) ($liveScope['policyEpoch'] ?? 0);
        $permissionVersion = (int) ($liveScope['permissionVersion'] ?? 0);
        $mappingVersion = (int) ($liveScope['mappingVersion'] ?? 0);
        $assignmentEpoch = (int) ($liveScope['assignmentEpoch'] ?? 0);
        $appGrantEpoch = (int) ($liveScope['appGrantEpoch'] ?? 1);
        $sourceOriginLineageId = (string) ($liveScope['sourceOriginLineageId'] ?? '');
        $sourceLineageId = (string) ($liveScope['sourceLineageId'] ?? '');
        $sourceDbWriterEpoch = (int) ($liveScope['sourceDbWriterEpoch'] ?? 0);
        $consumerRestoreGeneration = (int) ($liveScope['consumerRestoreGeneration'] ?? 0);

        $expectedByKey = [];
        $seenExpectedInvoices = [];
        foreach ($independentRows as $rawRow) {
            $row = $this->validateProjectionRow($rawRow, $orgId);
            if (isset($expectedByKey[$row['rowKey']])) {
                throw $this->problem(
                    409,
                    'aifina.subscription.body_conflict',
                    'Duplicate rowKey in independent direct reading: '.$row['rowKey'],
                    array_merge($auditCtx, ['mismatchKind' => 'independent_duplicate_key']),
                );
            }
            $invKey = $row['dealUuid'].':'.$row['invoiceId'];
            if (isset($seenExpectedInvoices[$invKey]) && $seenExpectedInvoices[$invKey] !== $row['currency']) {
                throw $this->problem(
                    409,
                    'aifina.subscription.body_conflict',
                    'Conflicting currency in independent direct reading for invoice '.$row['invoiceId'],
                    array_merge($auditCtx, ['mismatchKind' => 'independent_currency_conflict']),
                );
            }
            $seenExpectedInvoices[$invKey] = $row['currency'];
            $expectedByKey[$row['rowKey']] = $row;
        }
        ksort($expectedByKey);
        $expectedTotals = $this->computeTotalsByCurrency(array_values($expectedByKey));

        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        try {
            /** @var array{buildId: string, state: string, totalsByCurrency: list<array<string, mixed>>} */
            return $this->db->transaction(function () use (
                $buildId,
                $accountId,
                $companyId,
                $orgId,
                $externalSystem,
                $role,
                $directionScope,
                $policyEpoch,
                $permissionVersion,
                $mappingVersion,
                $assignmentEpoch,
                $appGrantEpoch,
                $sourceOriginLineageId,
                $sourceLineageId,
                $sourceDbWriterEpoch,
                $consumerRestoreGeneration,
                $independentSettlementVersion,
                $expectedByKey,
                $expectedTotals,
                $auditCtx,
                $nowIso,
            ): array {
                // 1. Acquire FOR UPDATE NOWAIT on the staging build and verify all live epochs,
                //    generations, revocation floor, tombstones, and TTL inside this transaction.
                $pubRes = $this->db->select(
                    'SELECT * FROM integration.aifina_projection_publish_build_v2(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                    [
                        $buildId,
                        $accountId,
                        $companyId,
                        $policyEpoch,
                        $permissionVersion,
                        $mappingVersion,
                        $assignmentEpoch,
                        $appGrantEpoch,
                        $sourceOriginLineageId,
                        $sourceLineageId,
                        $sourceDbWriterEpoch,
                        $consumerRestoreGeneration,
                        $nowIso,
                    ],
                );

                // 2. While holding the FOR UPDATE NOWAIT lock inside the same uncommitted transaction,
                //    read the build header (`builds.settlement_version`) and all rows via `read_v2`
                //    to verify full parity before committing switchover.
                $readRes = $this->db->select(
                    'SELECT * FROM integration.aifina_projection_read_v2(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                    [
                        $accountId,
                        $companyId,
                        $orgId,
                        $externalSystem,
                        $role,
                        $directionScope,
                        $policyEpoch,
                        $permissionVersion,
                        $mappingVersion,
                        $assignmentEpoch,
                        $appGrantEpoch,
                        $sourceOriginLineageId,
                        $sourceLineageId,
                        $sourceDbWriterEpoch,
                        $consumerRestoreGeneration,
                        $nowIso,
                    ],
                );

                if ($readRes === []) {
                    throw $this->problem(
                        409,
                        'aifina.subscription.reconciliation_required',
                        'Published build could not be verified inside switchover transaction; rolled back.',
                        array_merge($auditCtx, ['mismatchKind' => 'build_not_readable_in_tx']),
                    );
                }

                $readRow = (array) $readRes[0];
                if (
                    (isset($readRow['build_id']) && is_string($readRow['build_id']) && $readRow['build_id'] !== $buildId)
                    || (bool) ($readRow['expired'] ?? false)
                    || ! (bool) ($readRow['complete'] ?? false)
                ) {
                    throw $this->problem(
                        409,
                        'aifina.subscription.reconciliation_required',
                        'Staging build state or TTL failed verification inside switchover transaction; rolled back.',
                        array_merge($auditCtx, ['mismatchKind' => 'build_state_mismatch']),
                    );
                }

                $buildSettlementVersion = isset($readRow['settlement_version']) && is_string($readRow['settlement_version'])
                    ? $readRow['settlement_version']
                    : null;
                if ($buildSettlementVersion !== $independentSettlementVersion) {
                    throw $this->problem(
                        409,
                        'aifina.subscription.reconciliation_required',
                        sprintf(
                            'Build settlementVersion %s does not match independent direct reading position %s; build not published.',
                            $buildSettlementVersion ?? 'null',
                            $independentSettlementVersion,
                        ),
                        array_merge($auditCtx, [
                            'mismatchKind' => 'settlement_version_mismatch',
                            'buildSettlementVersion' => $buildSettlementVersion,
                        ]),
                    );
                }

                $rawRowsJson = is_string($readRow['rows_json'] ?? null) ? $readRow['rows_json'] : '[]';
                /** @var list<array<string, mixed>> $decodedRows */
                $decodedRows = json_decode($rawRowsJson, true, 64, JSON_THROW_ON_ERROR);

                $actualByKey = [];
                foreach ($decodedRows as $r) {
                    $key = (string) ($r['rowKey'] ?? '');
                    $ccy = (string) ($r['currency'] ?? '');
                    /** @var array<string, mixed> $tg */
                    $tg = is_array($r['totalGross'] ?? null) ? $r['totalGross'] : [];
                    /** @var array<string, mixed> $pd */
                    $pd = is_array($r['paid'] ?? null) ? $r['paid'] : [];
                    /** @var array<string, mixed> $du */
                    $du = is_array($r['due'] ?? null) ? $r['due'] : [];
                    $actualByKey[$key] = [
                        'rowKey' => $key,
                        'dealUuid' => (string) ($r['dealUuid'] ?? ''),
                        'invoiceId' => (string) ($r['invoiceId'] ?? ''),
                        'currency' => $ccy,
                        'documentStatus' => (string) ($r['documentStatus'] ?? ''),
                        'settlementState' => (string) ($r['settlementState'] ?? ''),
                        'documentRevision' => (string) ($r['documentRevision'] ?? ''),
                        'settlementVersion' => (string) ($r['settlementVersion'] ?? ''),
                        'totalGross' => ['minor' => (string) ($tg['minor'] ?? '0'), 'currency' => $ccy],
                        'paid' => ['minor' => (string) ($pd['minor'] ?? '0'), 'currency' => $ccy],
                        'due' => ['minor' => (string) ($du['minor'] ?? '0'), 'currency' => $ccy],
                        'openItemPresent' => (bool) ($r['openItemPresent'] ?? false),
                        'historyAvailable' => (bool) ($r['historyAvailable'] ?? false),
                    ];
                }
                ksort($actualByKey);

                $actualTotals = $this->computeTotalsByCurrency(array_values($actualByKey));

                if (array_keys($expectedByKey) !== array_keys($actualByKey)) {
                    throw $this->problem(
                        409,
                        'aifina.subscription.reconciliation_required',
                        'Projection keys diverge from independent direct reading; build not published.',
                        array_merge($auditCtx, [
                            'mismatchKind' => 'row_key_mismatch',
                            'totalsMatchedDespiteKeyMismatch' => $expectedTotals === $actualTotals,
                            'expectedRowCount' => count($expectedByKey),
                            'actualRowCount' => count($actualByKey),
                        ]),
                    );
                }

                foreach ($expectedByKey as $key => $exp) {
                    $act = $actualByKey[$key];
                    if (
                        $act['currency'] !== $exp['currency']
                        || $act['documentStatus'] !== $exp['documentStatus']
                        || $act['documentRevision'] !== $exp['documentRevision']
                        || $act['settlementVersion'] !== $exp['settlementVersion']
                        || $act['totalGross']['minor'] !== $exp['totalGross']['minor']
                        || $act['paid']['minor'] !== $exp['paid']['minor']
                        || $act['due']['minor'] !== $exp['due']['minor']
                        || $act['settlementState'] !== $exp['settlementState']
                        || $act['openItemPresent'] !== $exp['openItemPresent']
                        || $act['historyAvailable'] !== $exp['historyAvailable']
                    ) {
                        throw $this->problem(
                            409,
                            'aifina.subscription.reconciliation_required',
                            sprintf('Projection parity mismatch on row %s at %s; build not published.', $key, $independentSettlementVersion),
                            array_merge($auditCtx, [
                                'mismatchKind' => 'row_field_mismatch',
                                'rowKey' => $key,
                            ]),
                        );
                    }
                }

                if ($expectedTotals !== $actualTotals) {
                    throw $this->problem(
                        409,
                        'aifina.subscription.reconciliation_required',
                        'Projection currency totals diverge from independent direct reading; build not published.',
                        array_merge($auditCtx, ['mismatchKind' => 'totals_mismatch']),
                    );
                }

                $first = $pubRes !== [] ? (array) $pubRes[0] : [];

                return [
                    'buildId' => (string) ($first['build_id'] ?? $buildId),
                    'state' => (string) ($first['state'] ?? 'published'),
                    'totalsByCurrency' => $actualTotals,
                ];
            });
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, $liveScope);
        }
    }

    /**
     * Persists a row-level tombstone, deletes the hidden row from BOTH active (`published`) and
     * in-progress (`staging`) projection copies, clears derived totals, and returns measured
     * purge latency (`C62c`, `Z303`).
     *
     * @param array<string, mixed> $scope
     * @return array{
     *   tombstoneId: string,
     *   purgedBuilds: int,
     *   purgedRows: int,
     *   purgeDurationUs: int,
     *   purgeDurationMs: float,
     *   derivedTotalsCleared: bool,
     *   rollbackSupportedTo: string
     * }
     */
    #[\NoDiscard]
    public function purgeRevokedRow(
        array $scope,
        string $rowKey,
        string $dealUuid,
        string $invoiceId,
        string $currency,
        string $revocationEventId,
        string $reasonCode,
        ?int $appGrantEpoch = null,
    ): array {
        $this->assertUuidV7((string) $scope['accountId'], 'accountId');
        $this->assertUuidV7((string) $scope['companyId'], 'companyId');
        $this->assertUuidV7($dealUuid, 'dealUuid');
        if (preg_match(self::PREFIXED_ID_REGEX, $invoiceId) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'invoiceId does not match required format.');
        }
        if (preg_match(self::CURRENCY_REGEX, $currency) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'currency must be ISO-4217 uppercase 3-letter code.');
        }
        $expectedKey = sprintf('%s:%s:%s:%s', (string) $scope['orgId'], $dealUuid, $invoiceId, $currency);
        if ($rowKey !== $expectedKey) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', 'rowKey does not match orgId:dealUuid:invoiceId:currency.');
        }

        $effectiveGrantEpoch = $appGrantEpoch ?? (int) ($scope['appGrantEpoch'] ?? 1);
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $startedNs = hrtime(true);

        try {
            $res = $this->db->select(
                'SELECT * FROM integration.aifina_projection_purge_revoked_row_v1(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?::uuid, ?, ?::char(3), ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                [
                    (string) $scope['accountId'],
                    (string) $scope['companyId'],
                    (string) $scope['orgId'],
                    (string) $scope['externalSystem'],
                    (string) $scope['role'],
                    (string) $scope['directionScope'],
                    $rowKey,
                    $dealUuid,
                    $invoiceId,
                    $currency,
                    $revocationEventId,
                    (int) $scope['policyEpoch'],
                    (int) $scope['permissionVersion'],
                    (int) $scope['mappingVersion'],
                    (int) $scope['assignmentEpoch'],
                    $effectiveGrantEpoch,
                    $reasonCode,
                    $nowIso,
                ],
            );
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, $scope);
        }

        $wallUs = max(0, intdiv(hrtime(true) - $startedNs, 1000));
        $first = $res !== [] ? (array) $res[0] : [];
        $durationUs = isset($first['purge_duration_us']) ? max((int) $first['purge_duration_us'], $wallUs) : $wallUs;

        return [
            'tombstoneId' => (string) ($first['tombstone_id'] ?? ''),
            'purgedBuilds' => (int) ($first['purged_builds'] ?? 0),
            'purgedRows' => (int) ($first['purged_rows'] ?? 0),
            'purgeDurationUs' => $durationUs,
            'purgeDurationMs' => round($durationUs / 1000.0, 3),
            'derivedTotalsCleared' => true,
            'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
        ];
    }

    /**
     * Advances the monotonic scope-level revocation floor, immediately closes reads, and purges
     * rows from BOTH active (`published`) and in-progress (`staging`) copies below the new floor,
     * returning measured purge latency (`C62c`, `Z299`, `Z301`).
     *
     * @param array<string, mixed> $scope
     * @return array{
     *   purgedBuilds: int,
     *   purgedRows: int,
     *   purgeDurationUs: int,
     *   purgeDurationMs: float,
     *   minValidPolicyEpoch: int,
     *   minValidAppGrantEpoch: int,
     *   derivedTotalsCleared: bool,
     *   rollbackSupportedTo: string
     * }
     */
    #[\NoDiscard]
    public function purgeRevokedScope(
        array $scope,
        string $revocationEventId,
        string $reasonCode,
        int $minPolicyEpoch,
        int $minPermissionVersion,
        int $minMappingVersion,
        int $minAssignmentEpoch,
        int $minAppGrantEpoch,
    ): array {
        $this->assertUuidV7((string) $scope['accountId'], 'accountId');
        $this->assertUuidV7((string) $scope['companyId'], 'companyId');
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $startedNs = hrtime(true);

        try {
            $res = $this->db->select(
                'SELECT * FROM integration.aifina_projection_purge_revoked_scope_v1(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                [
                    (string) $scope['accountId'],
                    (string) $scope['companyId'],
                    (string) $scope['orgId'],
                    (string) $scope['externalSystem'],
                    (string) $scope['role'],
                    (string) $scope['directionScope'],
                    $minPolicyEpoch,
                    $minPermissionVersion,
                    $minMappingVersion,
                    $minAssignmentEpoch,
                    $minAppGrantEpoch,
                    $revocationEventId,
                    $reasonCode,
                    $nowIso,
                ],
            );
        } catch (Throwable $e) {
            throw $this->mapSqlException($e, $scope);
        }

        $wallUs = max(0, intdiv(hrtime(true) - $startedNs, 1000));
        $first = $res !== [] ? (array) $res[0] : [];
        $durationUs = isset($first['purge_duration_us']) ? max((int) $first['purge_duration_us'], $wallUs) : $wallUs;

        return [
            'purgedBuilds' => (int) ($first['purged_builds'] ?? 0),
            'purgedRows' => (int) ($first['purged_rows'] ?? 0),
            'purgeDurationUs' => $durationUs,
            'purgeDurationMs' => round($durationUs / 1000.0, 3),
            'minValidPolicyEpoch' => (int) ($first['min_valid_policy_epoch'] ?? $minPolicyEpoch),
            'minValidAppGrantEpoch' => (int) ($first['min_valid_app_grant_epoch'] ?? $minAppGrantEpoch),
            'derivedTotalsCleared' => true,
            'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
        ];
    }

    /**
     * Reads the current scope-level revocation floor and active row tombstones without exposing
     * direct table privileges (`C62c`).
     *
     * @param array<string, mixed> $scope
     * @return array{
     *   minValidPolicyEpoch: int,
     *   minValidPermissionVersion: int,
     *   minValidMappingVersion: int,
     *   minValidAssignmentEpoch: int,
     *   minValidAppGrantEpoch: int,
     *   lastRevocationEventId: ?string,
     *   lastPurgeDurationUs: ?int,
     *   tombstones: list<array<string, mixed>>
     * }
     */
    #[\NoDiscard]
    public function readRevocationState(array $scope): array
    {
        $res = $this->db->select(
            'SELECT * FROM integration.aifina_projection_check_revocation_state_v1(?::uuid, ?::uuid, ?, ?, ?, ?)',
            [
                (string) $scope['accountId'],
                (string) $scope['companyId'],
                (string) $scope['orgId'],
                (string) $scope['externalSystem'],
                (string) $scope['role'],
                (string) $scope['directionScope'],
            ],
        );

        $first = $res !== [] ? (array) $res[0] : [];
        $rawTombstones = isset($first['tombstones_json']) && is_string($first['tombstones_json'])
            ? $first['tombstones_json']
            : '[]';
        /** @var list<array<string, mixed>> $tombstones */
        $tombstones = json_decode($rawTombstones, true, 64, JSON_THROW_ON_ERROR);

        return [
            'minValidPolicyEpoch' => (int) ($first['min_valid_policy_epoch'] ?? 1),
            'minValidPermissionVersion' => (int) ($first['min_valid_permission_version'] ?? 1),
            'minValidMappingVersion' => (int) ($first['min_valid_mapping_version'] ?? 1),
            'minValidAssignmentEpoch' => (int) ($first['min_valid_assignment_epoch'] ?? 1),
            'minValidAppGrantEpoch' => (int) ($first['min_valid_app_grant_epoch'] ?? 1),
            'lastRevocationEventId' => isset($first['last_revocation_event_id']) && is_string($first['last_revocation_event_id'])
                ? $first['last_revocation_event_id']
                : null,
            'lastPurgeDurationUs' => isset($first['last_purge_duration_us']) ? (int) $first['last_purge_duration_us'] : null,
            'tombstones' => $tombstones,
        ];
    }

    /**
     * Withdraws a projection build from serving, clears totals, and optionally purges stored rows.
     *
     * @return array{buildId: string, state: string, deletedRows: int, policyEpoch: int, rollbackSupportedTo: string}
     */
    #[\NoDiscard]
    public function withdrawProjection(
        string $buildId,
        string $accountId,
        string $companyId,
        string $reason,
        string $problemCode,
        int $policyEpoch,
        bool $purgeRows = true,
    ): array {
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $res = $this->db->select(
            'SELECT * FROM integration.aifina_projection_withdraw_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?::boolean, ?::timestamptz)',
            [$buildId, $accountId, $companyId, $reason, $problemCode, $purgeRows ? 'true' : 'false', $nowIso],
        );
        $first = $res !== [] ? (array) $res[0] : [];

        return [
            'buildId' => (string) ($first['build_id'] ?? $buildId),
            'state' => (string) ($first['state'] ?? 'withdrawn'),
            'deletedRows' => (int) ($first['deleted_rows'] ?? 0),
            'policyEpoch' => $policyEpoch,
            'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
        ];
    }

    /**
     * Reads the active published projection strictly within live scope & permissions.
     * Never returns stale totals when permission is revoked, scope drifted, or copy is incomplete.
     *
     * @param array{
     *   accountId: string,
     *   companyId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   assignmentEpoch: int,
     *   consumerRestoreGeneration: int,
     *   hasDocPrimaryRead: bool,
     *   accessRevoked?: bool,
     *   mappingVersion?: int,
     *   appGrantEpoch?: int,
     *   sourceOriginLineageId?: string,
     *   sourceLineageId?: string,
     *   sourceDbWriterEpoch?: int,
     *   ttlSeconds?: int
     * } $liveScope
     * @return array{
     *   summaryVisible: bool,
     *   status: 'fresh'|'stale_offline'|'incomplete'|'revoked'|'no_connection',
     *   complete: bool,
     *   settlementVersion: ?string,
     *   sourceTimeUtc: ?string,
     *   stalenessSeconds: ?int,
     *   totalsByCurrency: ?list<array<string, mixed>>,
     *   rows: list<array<string, mixed>>,
     *   rollbackSupportedTo: string,
     *   reason: ?string
     * }
     */
    #[\NoDiscard]
    public function readProjection(array $liveScope, int $nowUnix, bool $networkAvailable = true): array
    {
        if (! $liveScope['hasDocPrimaryRead'] || ($liveScope['accessRevoked'] ?? false)) {
            return [
                'summaryVisible' => false,
                'status' => 'revoked',
                'complete' => false,
                'settlementVersion' => null,
                'sourceTimeUtc' => null,
                'stalenessSeconds' => null,
                'totalsByCurrency' => null,
                'rows' => [],
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                'reason' => 'access_revoked',
            ];
        }

        $nowIso = (new DateTimeImmutable('@'.$nowUnix))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $useStrictV2 = isset(
            $liveScope['mappingVersion'],
            $liveScope['appGrantEpoch'],
            $liveScope['sourceOriginLineageId'],
            $liveScope['sourceLineageId'],
            $liveScope['sourceDbWriterEpoch'],
        );

        if ($useStrictV2) {
            $res = $this->db->select(
                'SELECT * FROM integration.aifina_projection_read_v2(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                [
                    $liveScope['accountId'],
                    $liveScope['companyId'],
                    $liveScope['orgId'],
                    $liveScope['externalSystem'],
                    $liveScope['role'],
                    $liveScope['directionScope'],
                    $liveScope['policyEpoch'],
                    $liveScope['permissionVersion'],
                    $liveScope['mappingVersion'],
                    $liveScope['assignmentEpoch'],
                    $liveScope['appGrantEpoch'],
                    $liveScope['sourceOriginLineageId'],
                    $liveScope['sourceLineageId'],
                    $liveScope['sourceDbWriterEpoch'],
                    $liveScope['consumerRestoreGeneration'],
                    $nowIso,
                ],
            );
        } else {
            $res = $this->db->select(
                'SELECT * FROM integration.aifina_projection_read_v1(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
                [
                    $liveScope['accountId'],
                    $liveScope['companyId'],
                    $liveScope['orgId'],
                    $liveScope['externalSystem'],
                    $liveScope['role'],
                    $liveScope['directionScope'],
                    $liveScope['policyEpoch'],
                    $liveScope['permissionVersion'],
                    $liveScope['assignmentEpoch'],
                    $liveScope['consumerRestoreGeneration'],
                    $nowIso,
                ],
            );
        }

        if ($res === []) {
            return [
                'summaryVisible' => false,
                'status' => $networkAvailable ? 'revoked' : 'no_connection',
                'complete' => false,
                'settlementVersion' => null,
                'sourceTimeUtc' => null,
                'stalenessSeconds' => null,
                'totalsByCurrency' => null,
                'rows' => [],
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                'reason' => $networkAvailable ? 'no_matching_published_projection' : 'no_connection',
            ];
        }

        $row = (array) $res[0];
        $staleness = isset($row['staleness_seconds']) ? (int) $row['staleness_seconds'] : null;
        $sourceTime = isset($row['source_time_utc']) && is_string($row['source_time_utc']) ? $row['source_time_utc'] : null;
        $isExpired = (bool) ($row['expired'] ?? false)
            || (isset($liveScope['ttlSeconds']) && $staleness !== null && $staleness > $liveScope['ttlSeconds']);

        if ($isExpired) {
            return [
                'summaryVisible' => false,
                'status' => 'revoked',
                'complete' => false,
                'settlementVersion' => null,
                'sourceTimeUtc' => $sourceTime,
                'stalenessSeconds' => $staleness,
                'totalsByCurrency' => null,
                'rows' => [],
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                'reason' => 'projection_ttl_expired',
            ];
        }

        $complete = (bool) ($row['complete'] ?? false);
        $rawRowsJson = is_string($row['rows_json'] ?? null) ? $row['rows_json'] : '[]';
        /** @var list<array<string, mixed>> $decodedRows */
        $decodedRows = json_decode($rawRowsJson, true, 64, JSON_THROW_ON_ERROR);
        $settlementVersion = isset($row['settlement_version']) && is_string($row['settlement_version']) ? $row['settlement_version'] : null;

        if (! $complete) {
            return [
                'summaryVisible' => false,
                'status' => 'incomplete',
                'complete' => false,
                'settlementVersion' => $settlementVersion,
                'sourceTimeUtc' => $sourceTime,
                'stalenessSeconds' => $staleness,
                'totalsByCurrency' => null,
                'rows' => $decodedRows,
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
                'reason' => 'projection_incomplete_no_total',
            ];
        }

        $totals = $this->computeTotalsByCurrency($decodedRows);

        return [
            'summaryVisible' => true,
            'status' => $networkAvailable ? 'fresh' : 'stale_offline',
            'complete' => true,
            'settlementVersion' => $settlementVersion,
            'sourceTimeUtc' => $sourceTime,
            'stalenessSeconds' => $staleness,
            'totalsByCurrency' => $totals,
            'rows' => $decodedRows,
            'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
            'reason' => $networkAvailable ? null : 'offline_stale_verified_slice',
        ];
    }

    /**
     * @param array<string, mixed> $expectedScope
     * @return array<string, mixed>
     */
    private function decodeAndValidateCommonEnvelope(
        string $rawJson,
        string $expectedKind,
        array $expectedScope,
    ): array {
        $auditCtx = $this->scopeAuditContext($expectedScope);
        try {
            $canonical = $this->canonicalizer->canonicalize($rawJson, true);
            /** @var mixed $decoded */
            $decoded = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException $e) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid RFC 8785 JSON envelope: '.$e->getMessage(), $auditCtx);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Subscription envelope must be a JSON object.', $auditCtx);
        }

        $this->rejectForbiddenTokenKeys($decoded, $auditCtx);

        /** @var array<string, mixed> $payload */
        $payload = $decoded;

        $streamCode = (string) ($payload['streamCode'] ?? '');
        if ($streamCode !== self::STREAM_CODE) {
            throw $this->problem(
                422,
                'aifina.subscription.legacy_stream_rejected',
                sprintf("Stream '%s' rejected; expected '%s'.", $streamCode, self::STREAM_CODE),
                $auditCtx,
            );
        }
        if (($payload['legacyExportCursorsExcluded'] ?? null) !== true) {
            throw $this->problem(
                422,
                'aifina.subscription.legacy_stream_rejected',
                'legacyExportCursorsExcluded must be true.',
                $auditCtx,
            );
        }
        if (($payload['contractVersion'] ?? null) !== self::CONTRACT_VERSION || ($payload['schemaVersion'] ?? null) !== self::SCHEMA_VERSION) {
            throw $this->problem(422, 'aifina.subscription.unsupported_reader_version', 'Unsupported subscription contractVersion/schemaVersion.', $auditCtx);
        }
        if (($payload['envelopeKind'] ?? null) !== $expectedKind) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Unexpected envelopeKind; expected '.$expectedKind.'.', $auditCtx);
        }

        $minReader = $this->requireRegexString($payload, 'minReaderVersion', '/\A[1-9][0-9]*\.[0-9]+\z/');
        $readerVersion = isset($payload['readerVersion']) && is_string($payload['readerVersion'])
            ? $payload['readerVersion']
            : $minReader;
        $this->assertReaderCompatible($readerVersion, $minReader, $auditCtx);

        $this->requireRegexString($payload, 'tenantId', self::PREFIXED_ID_REGEX);
        $this->requireRegexString($payload, 'orgId', self::ORG_ID_REGEX);
        $this->requireNonEmptyString($payload, 'externalSystem', 1, 64);
        $this->requireNonEmptyString($payload, 'role', 2, 64);
        $this->requireNonEmptyString($payload, 'directionScope', 1, 512);
        $this->requireRegexString($payload, 'subscriptionId', self::SUB_ID_REGEX);

        $sourceGen = $this->validateSourceGeneration($payload['sourceGeneration'] ?? null, $auditCtx);
        $consumerGen = $this->validateConsumerGeneration($payload['consumerGeneration'] ?? null, $auditCtx);

        // Scope, epoch, mapping, assignment, and generation checks
        $stringBindings = [
            'tenantId' => 'tenantId',
            'orgId' => 'orgId',
            'externalSystem' => 'externalSystem',
            'role' => 'role',
            'directionScope' => 'directionScope',
            'subscriptionId' => 'subscriptionId',
        ];
        foreach ($stringBindings as $field => $scopeKey) {
            if (($payload[$field] ?? null) !== ($expectedScope[$scopeKey] ?? null)) {
                throw $this->problem(409, 'aifina.subscription.stale_cursor', sprintf('Envelope %s does not match active scope.', $field), $auditCtx);
            }
        }

        $intBindings = [
            'subscriptionVersion' => 'subscriptionVersion',
            'policyEpoch' => 'policyEpoch',
            'permissionVersion' => 'permissionVersion',
            'mappingVersion' => 'mappingVersion',
        ];
        foreach ($intBindings as $field => $scopeKey) {
            $val = $this->requirePositiveInt($payload, $field);
            if ($val !== ($expectedScope[$scopeKey] ?? null)) {
                throw $this->problem(409, 'aifina.subscription.stale_cursor', sprintf('Envelope %s does not match active scope.', $field), $auditCtx);
            }
        }

        $assignmentEpoch = $this->requirePositiveInt($payload, 'assignmentEpoch');
        if ($assignmentEpoch !== ($expectedScope['assignmentEpoch'] ?? null)) {
            throw $this->problem(409, 'aifina.subscription.assignment_changed', 'Assignment epoch mismatch; cursor stopped.', $auditCtx);
        }

        if (
            $sourceGen['originLineageId'] !== ($expectedScope['sourceOriginLineageId'] ?? null)
            || $sourceGen['lineageId'] !== ($expectedScope['sourceLineageId'] ?? null)
            || $sourceGen['dbWriterEpoch'] !== ($expectedScope['sourceDbWriterEpoch'] ?? null)
            || $consumerGen['restoreGeneration'] !== ($expectedScope['consumerRestoreGeneration'] ?? null)
        ) {
            throw $this->problem(409, 'aifina.subscription.generation_mismatch', 'Source or consumer restore generation mismatch.', $auditCtx);
        }

        return $payload;
    }

    /**
     * @param mixed $raw
     * @return array{commitSeq: int, tieBreakerId: string, walLsn: string, snapshotTxId: string}
     */
    private function validateWatermark(mixed $raw): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid watermark object.');
        }
        $commitSeq = $raw['commitSeq'] ?? null;
        if (! is_int($commitSeq) || $commitSeq < 0) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'watermark.commitSeq must be a non-negative integer.');
        }
        $tieBreakerId = $raw['tieBreakerId'] ?? null;
        if (! is_string($tieBreakerId) || strlen($tieBreakerId) > 128) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid watermark.tieBreakerId.');
        }
        $walLsn = $this->requireRegexString($raw, 'walLsn', self::WAL_LSN_REGEX);
        $snapshotTxId = $this->requireNonEmptyString($raw, 'snapshotTxId', 1, 64);

        return [
            'commitSeq' => $commitSeq,
            'tieBreakerId' => $tieBreakerId,
            'walLsn' => $walLsn,
            'snapshotTxId' => $snapshotTxId,
        ];
    }

    /**
     * @param mixed $raw
     * @param array<string, mixed> $auditCtx
     * @return array{originLineageId: string, lineageId: string, dbWriterEpoch: int}
     */
    private function validateSourceGeneration(mixed $raw, array $auditCtx = []): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.generation_mismatch', 'Missing sourceGeneration.', $auditCtx);
        }
        if (($raw['outsideRollbackSnapshot'] ?? null) !== true) {
            throw $this->problem(409, 'aifina.subscription.generation_mismatch', 'sourceGeneration must live outside rollback snapshot.', $auditCtx);
        }

        return [
            'originLineageId' => $this->requireNonEmptyString($raw, 'originLineageId', 4, 128),
            'lineageId' => $this->requireNonEmptyString($raw, 'lineageId', 4, 128),
            'dbWriterEpoch' => $this->requirePositiveInt($raw, 'dbWriterEpoch'),
        ];
    }

    /**
     * @param mixed $raw
     * @param array<string, mixed> $auditCtx
     * @return array{restoreGeneration: int}
     */
    private function validateConsumerGeneration(mixed $raw, array $auditCtx = []): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.generation_mismatch', 'Missing consumerGeneration.', $auditCtx);
        }
        if (($raw['outsideRollbackSnapshot'] ?? null) !== true) {
            throw $this->problem(409, 'aifina.subscription.generation_mismatch', 'consumerGeneration must live outside rollback snapshot.', $auditCtx);
        }

        return [
            'restoreGeneration' => $this->requirePositiveInt($raw, 'restoreGeneration'),
        ];
    }

    /**
     * @param mixed $raw
     * @return array{
     *   rowKey: string,
     *   dealUuid: string,
     *   invoiceId: string,
     *   currency: string,
     *   documentStatus: string,
     *   settlementState: string,
     *   documentRevision: string,
     *   settlementVersion: string,
     *   totalGross: array{minor: string, currency: string},
     *   paid: array{minor: string, currency: string},
     *   due: array{minor: string, currency: string},
     *   openItemPresent: bool,
     *   historyAvailable: bool,
     *   discrepancyCode: ?string
     * }
     */
    private function validateProjectionRow(mixed $raw, string $orgId): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Projection row must be an object.');
        }

        $rowKey = $this->requireNonEmptyString($raw, 'rowKey', 8, 256);
        $dealUuid = $this->requireRegexString($raw, 'dealUuid', self::UUIDV7_REGEX);
        $invoiceId = $this->requireRegexString($raw, 'invoiceId', self::PREFIXED_ID_REGEX);
        $currency = $this->requireRegexString($raw, 'currency', self::CURRENCY_REGEX);
        $expectedKey = sprintf('%s:%s:%s:%s', $orgId, $dealUuid, $invoiceId, $currency);
        if ($rowKey !== $expectedKey) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', 'rowKey does not match orgId:dealUuid:invoiceId:currency.');
        }

        $docStatus = $this->requireNonEmptyString($raw, 'documentStatus', 1, 32);
        if (! in_array($docStatus, self::ALLOWED_DOC_STATUSES, true)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid documentStatus: '.$docStatus);
        }
        $settlementState = $this->requireNonEmptyString($raw, 'settlementState', 1, 64);
        if (! in_array($settlementState, self::ALLOWED_SETTLEMENT_STATES, true)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid settlementState: '.$settlementState);
        }

        $totalGross = $this->validateMoney($raw['totalGross'] ?? null, $currency, 'totalGross');
        $paid = $this->validateMoney($raw['paid'] ?? null, $currency, 'paid');
        $due = $this->validateMoney($raw['due'] ?? null, $currency, 'due');

        $discrepancyCode = null;
        if (isset($raw['discrepancyCode'])) {
            if (! is_string($raw['discrepancyCode']) || strlen($raw['discrepancyCode']) > 64) {
                throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid discrepancyCode.');
            }
            $discrepancyCode = $raw['discrepancyCode'];
        }

        return [
            'rowKey' => $rowKey,
            'dealUuid' => $dealUuid,
            'invoiceId' => $invoiceId,
            'currency' => $currency,
            'documentStatus' => $docStatus,
            'settlementState' => $settlementState,
            'documentRevision' => $this->requireRegexString($raw, 'documentRevision', self::DOC_REVISION_REGEX),
            'settlementVersion' => $this->requireRegexString($raw, 'settlementVersion', self::SETTLEMENT_VERSION_REGEX),
            'totalGross' => $totalGross,
            'paid' => $paid,
            'due' => $due,
            'openItemPresent' => $this->requireBool($raw, 'openItemPresent'),
            'historyAvailable' => $this->requireBool($raw, 'historyAvailable'),
            'discrepancyCode' => $discrepancyCode,
        ];
    }

    /**
     * @param mixed $raw
     * @return array{
     *   eventId: string,
     *   prevEventId: ?string,
     *   commitSeq: int,
     *   opKind: string,
     *   rowKey: string,
     *   dealUuid: string,
     *   invoiceId: string,
     *   currency: string,
     *   settlementVersion: string,
     *   bodyDigest: string,
     *   row: ?array<string, mixed>,
     *   pageIndex: int,
     *   pageCount: int,
     *   isIdempotentReplay: bool
     * }
     */
    private function validateChangeEvent(mixed $raw, string $orgId): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Change event must be an object.');
        }

        $eventId = $this->requireNonEmptyString($raw, 'eventId', 8, 128);
        $prevEventId = $this->optionalNullableString($raw, 'prevEventId', 8, 128);
        $commitSeq = $this->requirePositiveInt($raw, 'commitSeq');
        $opKind = $this->requireNonEmptyString($raw, 'opKind', 1, 64);
        if (! in_array($opKind, self::ALLOWED_OP_KINDS, true)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'Invalid opKind: '.$opKind);
        }

        $rowKey = $this->requireNonEmptyString($raw, 'rowKey', 8, 256);
        $dealUuid = $this->requireRegexString($raw, 'dealUuid', self::UUIDV7_REGEX);
        $invoiceId = $this->requireRegexString($raw, 'invoiceId', self::PREFIXED_ID_REGEX);
        $currency = $this->requireRegexString($raw, 'currency', self::CURRENCY_REGEX);
        $expectedKey = sprintf('%s:%s:%s:%s', $orgId, $dealUuid, $invoiceId, $currency);
        if ($rowKey !== $expectedKey) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', 'Event rowKey does not match orgId:dealUuid:invoiceId:currency.');
        }

        $settlementVersion = $this->requireRegexString($raw, 'settlementVersion', self::SETTLEMENT_VERSION_REGEX);
        $bodyDigest = $this->requireRegexString($raw, 'bodyDigest', self::SHA256_REF_REGEX);
        $pageIndex = $this->requirePositiveInt($raw, 'pageIndex');
        $pageCount = $this->requirePositiveInt($raw, 'pageCount');
        if ($pageIndex > $pageCount) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', 'pageIndex exceeds pageCount.');
        }
        $isReplay = $this->requireBool($raw, 'isIdempotentReplay');

        $rawRow = $raw['row'] ?? null;
        $validatedRow = null;
        if ($opKind === 'UPSERT') {
            $validatedRow = $this->validateProjectionRow($rawRow, $orgId);
            if ($validatedRow['rowKey'] !== $rowKey || $validatedRow['currency'] !== $currency) {
                throw $this->problem(409, 'aifina.subscription.body_conflict', 'Event row identity does not match change event envelope.');
            }
        } elseif (in_array($opKind, ['DELETE', 'TOMBSTONE_ACCESS_REVOKED'], true) && $rawRow !== null) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', $opKind.' event must have null row.');
        }

        return [
            'eventId' => $eventId,
            'prevEventId' => $prevEventId,
            'commitSeq' => $commitSeq,
            'opKind' => $opKind,
            'rowKey' => $rowKey,
            'dealUuid' => $dealUuid,
            'invoiceId' => $invoiceId,
            'currency' => $currency,
            'settlementVersion' => $settlementVersion,
            'bodyDigest' => $bodyDigest,
            'row' => $validatedRow,
            'pageIndex' => $pageIndex,
            'pageCount' => $pageCount,
            'isIdempotentReplay' => $isReplay,
        ];
    }

    /**
     * @param mixed $raw
     * @return array{minor: string, currency: string}
     */
    private function validateMoney(mixed $raw, string $expectedCurrency, string $field): array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $field.' must be a WireMoney object.');
        }
        $minor = $raw['minor'] ?? null;
        if (! is_string($minor) || preg_match(self::MINOR_REGEX, $minor) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $field.'.minor must be an exact integer string.');
        }
        $currency = $this->requireRegexString($raw, 'currency', self::CURRENCY_REGEX);
        if ($currency !== $expectedCurrency) {
            throw $this->problem(409, 'aifina.subscription.body_conflict', sprintf('%s currency %s mismatches row currency %s.', $field, $currency, $expectedCurrency));
        }

        return ['minor' => $minor, 'currency' => $currency];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function computeTotalsByCurrency(array $rows): array
    {
        /** @var array<string, array{gross: int, paid: int, due: int, count: int}> $byCurrency */
        $byCurrency = [];
        foreach ($rows as $row) {
            $ccy = (string) ($row['currency'] ?? '');
            /** @var array{minor: string, currency: string} $gross */
            $gross = $row['totalGross'];
            /** @var array{minor: string, currency: string} $paid */
            $paid = $row['paid'];
            /** @var array{minor: string, currency: string} $due */
            $due = $row['due'];

            if (! isset($byCurrency[$ccy])) {
                $byCurrency[$ccy] = ['gross' => 0, 'paid' => 0, 'due' => 0, 'count' => 0];
            }
            $byCurrency[$ccy]['gross'] += (int) $gross['minor'];
            $byCurrency[$ccy]['paid'] += (int) $paid['minor'];
            $byCurrency[$ccy]['due'] += (int) $due['minor'];
            $byCurrency[$ccy]['count']++;
        }
        ksort($byCurrency);

        $out = [];
        foreach ($byCurrency as $ccy => $agg) {
            $out[] = [
                'currency' => $ccy,
                'totalGross' => ['minor' => (string) $agg['gross'], 'currency' => $ccy],
                'paid' => ['minor' => (string) $agg['paid'], 'currency' => $ccy],
                'due' => ['minor' => (string) $agg['due'], 'currency' => $ccy],
                'invoiceCount' => $agg['count'],
            ];
        }

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @param array<string, mixed> $auditCtx
     */
    private function rejectForbiddenTokenKeys(array $node, array $auditCtx = []): void
    {
        foreach ($node as $key => $value) {
            if (is_string($key) && in_array($key, self::FORBIDDEN_TOKEN_KEYS, true)) {
                throw $this->problem(422, 'aifina.subscription.body_conflict', 'Forbidden credential/token field in projection payload: '.$key, $auditCtx);
            }
            if (is_array($value)) {
                $this->rejectForbiddenTokenKeys($value, $auditCtx);
            }
        }
    }

    /**
     * @param array<string, mixed> $auditCtx
     */
    private function assertReaderCompatible(string $readerVersion, string $minReaderVersion, array $auditCtx = []): void
    {
        $parse = static function (string $ver): ?array {
            $parts = explode('.', $ver, 2);
            if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
                return null;
            }

            return [(int) $parts[0], (int) $parts[1]];
        };

        $rv = $parse($readerVersion);
        $mv = $parse($minReaderVersion);
        if ($rv === null || $mv === null || $rv[0] < $mv[0] || ($rv[0] === $mv[0] && $rv[1] < $mv[1])) {
            throw $this->problem(
                426,
                'aifina.subscription.unsupported_reader_version',
                sprintf("Reader version '%s' is below minReaderVersion '%s'.", $readerVersion, $minReaderVersion),
                $auditCtx,
            );
        }
    }

    /**
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function scopeAuditContext(array $scope, array $extra = []): array
    {
        return array_merge([
            'policyEpoch' => (int) ($scope['policyEpoch'] ?? 0),
            'permissionVersion' => (int) ($scope['permissionVersion'] ?? 0),
            'assignmentEpoch' => (int) ($scope['assignmentEpoch'] ?? 0),
            'publishedEffects' => 0,
        ], $extra);
    }

    /**
     * @param array<string, mixed> $expectedScope
     */
    private function mapSqlException(Throwable $e, array $expectedScope): DomainProblem
    {
        $msg = $e->getMessage();
        foreach ([
            'aifina.subscription.gap_detected' => 409,
            'aifina.subscription.body_conflict' => 409,
            'aifina.subscription.stale_cursor' => 409,
            'aifina.subscription.assignment_changed' => 409,
            'aifina.subscription.generation_mismatch' => 409,
            'aifina.subscription.reconciliation_required' => 409,
            'aifina.subscription.inactive' => 403,
            'aifina.subscription.legacy_stream_rejected' => 422,
        ] as $code => $status) {
            if (str_contains($msg, $code)) {
                return $this->problem($status, $code, $msg, $this->scopeAuditContext($expectedScope));
            }
        }

        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'aifina.subscription_apply_failed',
            detail: 'Projection apply transaction failed: '.$msg,
            context: array_merge([
                'contractCode' => 'aifina.subscription.apply_failed',
                'cursorStopped' => true,
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
            ], $this->scopeAuditContext($expectedScope)),
            httpStatusOverride: 409,
            previous: $e,
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function problem(int $status, string $code, string $detail, array $extra = []): DomainProblem
    {
        $category = match ($status) {
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            default => ProblemCategory::Validation,
        };
        $errorCode = str_starts_with($code, 'aifina.subscription.')
            ? 'aifina.subscription_'.substr($code, strlen('aifina.subscription.'))
            : $code;

        return new DomainProblem(
            category: $category,
            errorCode: $errorCode,
            detail: $detail,
            context: array_merge([
                'contractCode' => $code,
                'cursorStopped' => true,
                'rollbackSupportedTo' => self::ROLLBACK_FALLBACK,
            ], $extra),
            httpStatusOverride: $status,
        );
    }

    private function assertUuidV7(string $value, string $field): void
    {
        if (preg_match(self::UUIDV7_REGEX, $value) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $field.' must be a valid UUIDv7.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireNonEmptyString(array $data, string $key, int $min, int $max): string
    {
        $val = $data[$key] ?? null;
        if (! is_string($val)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $key.' must be a string.');
        }
        $len = strlen($val);
        if ($len < $min || $len > $max || trim($val) === '') {
            throw $this->problem(422, 'aifina.subscription.body_conflict', sprintf('%s length must be between %d and %d.', $key, $min, $max));
        }

        return $val;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalNullableString(array $data, string $key, int $min, int $max): ?string
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        return $this->requireNonEmptyString($data, $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireRegexString(array $data, string $key, string $pattern): string
    {
        $val = $data[$key] ?? null;
        if (! is_string($val) || preg_match($pattern, $val) !== 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $key.' does not match required format.');
        }

        return $val;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requirePositiveInt(array $data, string $key): int
    {
        $val = $data[$key] ?? null;
        if (! is_int($val) || $val < 1) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $key.' must be an integer >= 1.');
        }

        return $val;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireBool(array $data, string $key): bool
    {
        $val = $data[$key] ?? null;
        if (! is_bool($val)) {
            throw $this->problem(422, 'aifina.subscription.body_conflict', $key.' must be a boolean.');
        }

        return $val;
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
