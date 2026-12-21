<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignReceiptVerifier;

final readonly class PgCampaignAttributionRepository
{
    public const ATTRIBUTION_WINDOW_DAYS = 30;

    public function __construct(
        private ScopedDatabasePort $database,
        private CampaignReceiptVerifier $verifier = new CampaignReceiptVerifier(),
    ) {}

    /**
     * Record a verified simulator click receipt for a confirmed campaign recipient delivery attempt.
     *
     * @return array<string, mixed>
     */
    public function recordClickReceipt(
        string $attemptId,
        string $eventId,
        string $occurredAt,
        ?string $intakeChannel = null,
    ): array {
        $attemptId = strtolower($attemptId);
        $eventId = strtolower($eventId);
        $occurred = $this->parseTimestamp($occurredAt);

        return $this->database->run(function () use ($attemptId, $eventId, $occurred, $intakeChannel): array {
            $db = $this->database->connection();
            $companyId = $this->database->scope()->scopeId;

            $recipient = $db->selectOne(
                'SELECT cr.id AS campaign_recipient_id, cr.run_id, cr.recipient_id, cr.state,
                        r.campaign_id, c.list_id, c.channel, c.purpose
                 FROM sales.campaign_recipients cr
                 JOIN sales.campaign_runs r
                   ON r.company_id = cr.company_id AND r.id = cr.run_id
                 JOIN sales.campaigns c
                   ON c.company_id = r.company_id AND c.id = r.campaign_id
                 WHERE cr.company_id = ? AND cr.current_delivery_id = ?',
                [$companyId, $attemptId],
            );

            if ($recipient === null || (string) $recipient->state !== 'confirmed') {
                throw SalesProblems::fromCode(
                    'resource_not_found',
                    404,
                    'Confirmed campaign delivery attempt not found in active company scope.',
                );
            }

            if ($this->isConsentRevokedOrSuppressed(
                $companyId,
                (string) $recipient->recipient_id,
                (string) $recipient->list_id,
                (string) $recipient->channel,
                (string) $recipient->purpose,
            )) {
                throw SalesProblems::fromCode(
                    'consent_revoked',
                    409,
                    'Recipient consent has been revoked or suppressed; new click processing is blocked.',
                );
            }

            $campaignRecipientId = strtolower((string) $recipient->campaign_recipient_id);

            $existing = $db->selectOne(
                'SELECT id, campaign_recipient_id, simulator_event_id, occurred_at
                 FROM sales.campaign_click_receipts
                 WHERE company_id = ? AND simulator_event_id = ?',
                [$companyId, $eventId],
            );

            if ($existing !== null) {
                if (strtolower((string) $existing->campaign_recipient_id) !== $campaignRecipientId) {
                    throw SalesProblems::fromCode(
                        'click_receipt_conflict',
                        409,
                        'Event ID is already bound to a different campaign recipient.',
                    );
                }

                $receiptId = strtolower((string) $existing->id);
                $storedAt = (string) $existing->occurred_at;

                return [
                    'id' => $receiptId,
                    'campaignRecipientId' => $campaignRecipientId,
                    'campaignId' => strtolower((string) $recipient->campaign_id),
                    'runId' => strtolower((string) $recipient->run_id),
                    'recipientId' => strtolower((string) $recipient->recipient_id),
                    'simulatorEventId' => $eventId,
                    'occurredAt' => $storedAt,
                    'replayed' => true,
                    'receipt' => $this->verifier->issue([
                        'companyId' => $companyId,
                        'campaignId' => (string) $recipient->campaign_id,
                        'runId' => (string) $recipient->run_id,
                        'campaignRecipientId' => $campaignRecipientId,
                        'recipientId' => (string) $recipient->recipient_id,
                        'clickReceiptId' => $receiptId,
                        'simulatorEventId' => $eventId,
                        'occurredAt' => $storedAt,
                        'intakeChannel' => $intakeChannel,
                    ]),
                ];
            }

            $inserted = $db->selectOne(
                'INSERT INTO sales.campaign_click_receipts
                    (company_id, campaign_recipient_id, simulator_event_id, occurred_at)
                 VALUES (?, ?, ?, ?)
                 RETURNING id, occurred_at',
                [$companyId, $campaignRecipientId, $eventId, $occurred->format(DATE_ATOM)],
            );

            $receiptId = strtolower((string) $inserted->id);
            $storedAt = (string) $inserted->occurred_at;

            return [
                'id' => $receiptId,
                'campaignRecipientId' => $campaignRecipientId,
                'campaignId' => strtolower((string) $recipient->campaign_id),
                'runId' => strtolower((string) $recipient->run_id),
                'recipientId' => strtolower((string) $recipient->recipient_id),
                'simulatorEventId' => $eventId,
                'occurredAt' => $storedAt,
                'replayed' => false,
                'receipt' => $this->verifier->issue([
                    'companyId' => $companyId,
                    'campaignId' => (string) $recipient->campaign_id,
                    'runId' => (string) $recipient->run_id,
                    'campaignRecipientId' => $campaignRecipientId,
                    'recipientId' => (string) $recipient->recipient_id,
                    'clickReceiptId' => $receiptId,
                    'simulatorEventId' => $eventId,
                    'occurredAt' => $storedAt,
                    'intakeChannel' => $intakeChannel,
                ]),
            ];
        });
    }

    /**
     * Resolve the winning click receipt within the 30-day attribution window for a verified campaignProof.
     * Returns null when the receipt is outside the 30-day window or consent is revoked.
     *
     * @return ?array{campaign_recipient_id: string, campaign_click_receipt_id: string, campaign_attributed_at: string}
     */
    public function resolveAttributionForProof(
        string $campaignProof,
        string $intakeChannel,
        ?DateTimeImmutable $requestAt = null,
    ): ?array {
        $referenceTime = $requestAt ?? new DateTimeImmutable('now');

        return $this->database->run(function () use ($campaignProof, $intakeChannel, $referenceTime): ?array {
            $companyId = $this->database->scope()->scopeId;
            $claims = $this->verifier->verify($campaignProof, $companyId, $intakeChannel, $referenceTime);
            $db = $this->database->connection();

            $recipient = $db->selectOne(
                'SELECT cr.id, cr.recipient_id, cr.state, c.list_id, c.channel, c.purpose
                 FROM sales.campaign_recipients cr
                 JOIN sales.campaign_runs r
                   ON r.company_id = cr.company_id AND r.id = cr.run_id
                 JOIN sales.campaigns c
                   ON c.company_id = r.company_id AND c.id = r.campaign_id
                 WHERE cr.company_id = ? AND cr.id = ? AND r.id = ? AND c.id = ?',
                [$companyId, $claims['campaign_recipient_id'], $claims['run_id'], $claims['campaign_id']],
            );

            if ($recipient === null || (string) $recipient->state !== 'confirmed') {
                return null;
            }

            if ($this->isConsentRevokedOrSuppressed(
                $companyId,
                (string) $recipient->recipient_id,
                (string) $recipient->list_id,
                (string) $recipient->channel,
                (string) $recipient->purpose,
            )) {
                return null;
            }

            $proofReceipt = $db->selectOne(
                'SELECT id, occurred_at
                 FROM sales.campaign_click_receipts
                 WHERE company_id = ? AND campaign_recipient_id = ? AND id = ? AND simulator_event_id = ?',
                [$companyId, $claims['campaign_recipient_id'], $claims['click_receipt_id'], $claims['simulator_event_id']],
            );

            if ($proofReceipt === null) {
                return null;
            }

            $windowStart = $referenceTime->modify('-'.self::ATTRIBUTION_WINDOW_DAYS.' days');

            // Last confirmed touch before request within 30-day window; tie-break by greatest ID.
            $winning = $db->selectOne(
                'SELECT id, occurred_at
                 FROM sales.campaign_click_receipts
                 WHERE company_id = ?
                   AND campaign_recipient_id = ?
                   AND occurred_at <= ?
                   AND occurred_at >= ?
                 ORDER BY occurred_at DESC, id DESC
                 LIMIT 1',
                [
                    $companyId,
                    $claims['campaign_recipient_id'],
                    $referenceTime->format(DATE_ATOM),
                    $windowStart->format(DATE_ATOM),
                ],
            );

            if ($winning === null) {
                return null;
            }

            return [
                'campaign_recipient_id' => $claims['campaign_recipient_id'],
                'campaign_click_receipt_id' => strtolower((string) $winning->id),
                'campaign_attributed_at' => $referenceTime->format(DATE_ATOM),
            ];
        });
    }

    /**
     * Persist attribution on an existing sales.requests row once; repeats do not overwrite.
     *
     * @return array<string, mixed>
     */
    public function attachAttributionToRequest(
        string $requestId,
        string $campaignProof,
        string $intakeChannel,
        ?DateTimeImmutable $requestAt = null,
    ): array {
        $requestId = strtolower($requestId);
        $resolved = $this->resolveAttributionForProof($campaignProof, $intakeChannel, $requestAt);

        return $this->database->run(function () use ($requestId, $resolved): array {
            $db = $this->database->connection();
            $companyId = $this->database->scope()->scopeId;

            $existing = $db->selectOne(
                'SELECT id, campaign_recipient_id, campaign_click_receipt_id, campaign_attributed_at
                 FROM sales.requests
                 WHERE company_id = ? AND id = ?
                 FOR UPDATE',
                [$companyId, $requestId],
            );

            if ($existing === null) {
                throw SalesProblems::fromCode('resource_not_found', 404, 'Sales request not found.');
            }

            if ($existing->campaign_recipient_id !== null) {
                return [
                    'requestId' => $requestId,
                    'attributed' => true,
                    'changed' => false,
                    'campaignRecipientId' => strtolower((string) $existing->campaign_recipient_id),
                    'campaignClickReceiptId' => strtolower((string) $existing->campaign_click_receipt_id),
                    'campaignAttributedAt' => (string) $existing->campaign_attributed_at,
                ];
            }

            if ($resolved === null) {
                return [
                    'requestId' => $requestId,
                    'attributed' => false,
                    'changed' => false,
                    'campaignRecipientId' => null,
                    'campaignClickReceiptId' => null,
                    'campaignAttributedAt' => null,
                ];
            }

            $db->update(
                'UPDATE sales.requests
                 SET campaign_recipient_id = ?,
                     campaign_click_receipt_id = ?,
                     campaign_attributed_at = ?
                 WHERE company_id = ? AND id = ? AND campaign_recipient_id IS NULL',
                [
                    $resolved['campaign_recipient_id'],
                    $resolved['campaign_click_receipt_id'],
                    $resolved['campaign_attributed_at'],
                    $companyId,
                    $requestId,
                ],
            );

            return [
                'requestId' => $requestId,
                'attributed' => true,
                'changed' => true,
                'campaignRecipientId' => $resolved['campaign_recipient_id'],
                'campaignClickReceiptId' => $resolved['campaign_click_receipt_id'],
                'campaignAttributedAt' => $resolved['campaign_attributed_at'],
            ];
        });
    }

    /**
     * Read campaign attribution funnel & table after ACL filtering.
     *
     * @param ?list<string> $visibleRequestIds
     * @param ?list<string> $visibleDealIds
     * @return array<string, mixed>
     */
    public function readAttribution(
        string $campaignId,
        ?string $from,
        ?string $until,
        ?string $channel,
        ?string $cursor,
        int $limit,
        bool $canViewAmounts,
        ?array $visibleRequestIds = null,
        ?array $visibleDealIds = null,
    ): array {
        $campaignId = strtolower($campaignId);
        $fromTs = $from !== null ? $this->parseTimestamp($from)->format(DATE_ATOM) : null;
        $untilTs = $until !== null ? $this->parseTimestamp($until)->format(DATE_ATOM) : null;
        $limit = max(1, min(100, $limit));

        return $this->database->run(function () use (
            $campaignId, $fromTs, $untilTs, $channel, $cursor, $limit, $canViewAmounts, $visibleRequestIds, $visibleDealIds
        ): array {
            $db = $this->database->connection();
            $companyId = $this->database->scope()->scopeId;

            $campaign = $db->selectOne(
                'SELECT id, name, channel, state
                 FROM sales.campaigns
                 WHERE company_id = ? AND id = ?',
                [$companyId, $campaignId],
            );

            if ($campaign === null) {
                throw SalesProblems::fromCode('resource_not_found', 404, 'Campaign not found.');
            }

            if ($channel !== null && (string) $campaign->channel !== $channel) {
                return $this->emptyReport($campaignId, $fromTs, $untilTs, $channel, $canViewAmounts);
            }

            $deliveryStats = $db->selectOne(
                'SELECT
                    COUNT(*) FILTER (WHERE cr.current_delivery_id IS NOT NULL) AS attempts,
                    COUNT(*) FILTER (WHERE cr.state = \'confirmed\') AS deliveries
                 FROM sales.campaign_recipients cr
                 JOIN sales.campaign_runs r
                   ON r.company_id = cr.company_id AND r.id = cr.run_id
                 WHERE cr.company_id = ? AND r.campaign_id = ?',
                [$companyId, $campaignId],
            );

            $clickParams = [$companyId, $campaignId];
            $clickWhere = 'WHERE ccr.company_id = ? AND r.campaign_id = ?';
            if ($fromTs !== null) {
                $clickWhere .= ' AND ccr.occurred_at >= ?';
                $clickParams[] = $fromTs;
            }
            if ($untilTs !== null) {
                $clickWhere .= ' AND ccr.occurred_at <= ?';
                $clickParams[] = $untilTs;
            }

            $clickStats = $db->selectOne(
                "SELECT
                    COUNT(DISTINCT ccr.simulator_event_id) AS clicks,
                    COUNT(DISTINCT ccr.campaign_recipient_id) AS unique_recipients
                 FROM sales.campaign_click_receipts ccr
                 JOIN sales.campaign_recipients cr
                   ON cr.company_id = ccr.company_id AND cr.id = ccr.campaign_recipient_id
                 JOIN sales.campaign_runs r
                   ON r.company_id = cr.company_id AND r.id = cr.run_id
                 {$clickWhere}",
                $clickParams,
            );

            $reqParams = [$companyId, $campaignId];
            $reqWhere = 'WHERE req.company_id = ? AND r.campaign_id = ? AND req.campaign_recipient_id IS NOT NULL';
            if ($fromTs !== null) {
                $reqWhere .= ' AND req.campaign_attributed_at >= ?';
                $reqParams[] = $fromTs;
            }
            if ($untilTs !== null) {
                $reqWhere .= ' AND req.campaign_attributed_at <= ?';
                $reqParams[] = $untilTs;
            }

            $requestRows = $db->select(
                "SELECT req.id AS request_id,
                        req.campaign_recipient_id,
                        req.campaign_click_receipt_id,
                        req.campaign_attributed_at
                 FROM sales.requests req
                 JOIN sales.campaign_recipients cr
                   ON cr.company_id = req.company_id AND cr.id = req.campaign_recipient_id
                 JOIN sales.campaign_runs r
                   ON r.company_id = cr.company_id AND r.id = cr.run_id
                 {$reqWhere}
                 ORDER BY req.campaign_attributed_at DESC, req.id DESC",
                $reqParams,
            );

            $visibleRequestSet = $visibleRequestIds !== null
                ? array_flip(array_map('strtolower', $visibleRequestIds))
                : null;
            $visibleDealSet = $visibleDealIds !== null
                ? array_flip(array_map('strtolower', $visibleDealIds))
                : null;

            $filteredRequests = [];
            foreach ($requestRows as $row) {
                $reqId = strtolower((string) $row->request_id);
                if ($visibleRequestSet !== null && !isset($visibleRequestSet[$reqId])) {
                    continue;
                }
                $filteredRequests[$reqId] = $row;
            }

            $requestIds = array_keys($filteredRequests);
            $wonDealsById = [];
            $diagnostics = [];

            if ($requestIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($requestIds), '?'));
                $dealRows = $db->select(
                    "SELECT d.id AS deal_id,
                            d.status,
                            d.currency,
                            d.amount_minor,
                            d.source_request_id AS direct_request_id,
                            l.source_request_id AS lead_request_id
                     FROM sales.deals d
                     LEFT JOIN sales.leads l
                       ON l.company_id = d.company_id AND l.id = d.source_lead_id
                     WHERE d.company_id = ?
                       AND d.archived_at IS NULL
                       AND (d.source_request_id IN ({$placeholders})
                            OR l.source_request_id IN ({$placeholders}))",
                    array_merge([$companyId], $requestIds, $requestIds),
                );

                foreach ($dealRows as $deal) {
                    $dealId = strtolower((string) $deal->deal_id);
                    if ($visibleDealSet !== null && !isset($visibleDealSet[$dealId])) {
                        continue;
                    }
                    $directReq = $deal->direct_request_id !== null ? strtolower((string) $deal->direct_request_id) : null;
                    $leadReq = $deal->lead_request_id !== null ? strtolower((string) $deal->lead_request_id) : null;

                    if ($directReq !== null && $leadReq !== null && $directReq !== $leadReq) {
                        $diagnostics[] = [
                            'code' => 'deal_source_divergence',
                            'dealId' => $dealId,
                            'selectedSourceRequestId' => $directReq,
                            'leadSourceRequestId' => $leadReq,
                        ];
                    }

                    // Direct link has priority over lead path; choose once per deal.
                    $chosenRequestId = $directReq ?? $leadReq;
                    if ($chosenRequestId === null || !isset($filteredRequests[$chosenRequestId])) {
                        continue;
                    }

                    if ((string) $deal->status !== 'won') {
                        continue;
                    }

                    if (!isset($wonDealsById[$dealId])) {
                        $wonDealsById[$dealId] = [
                            'dealId' => $dealId,
                            'requestId' => $chosenRequestId,
                            'currency' => (string) $deal->currency,
                            'amountMinor' => (int) $deal->amount_minor,
                        ];
                    }
                }
            }

            $revenueByCurrency = [];
            if ($canViewAmounts) {
                foreach ($wonDealsById as $deal) {
                    $curr = $deal['currency'];
                    $revenueByCurrency[$curr] = ($revenueByCurrency[$curr] ?? 0) + $deal['amountMinor'];
                }
                ksort($revenueByCurrency);
            }

            // Build table items (one row per attributed request, linked to its won deals if any)
            $dealsByRequest = [];
            foreach ($wonDealsById as $deal) {
                $dealsByRequest[$deal['requestId']][] = $deal;
            }

            $allItems = [];
            foreach ($filteredRequests as $reqId => $row) {
                $reqDeals = $dealsByRequest[$reqId] ?? [];
                $item = [
                    'requestId' => $reqId,
                    'campaignRecipientId' => strtolower((string) $row->campaign_recipient_id),
                    'clickReceiptId' => strtolower((string) $row->campaign_click_receipt_id),
                    'attributedAt' => (string) $row->campaign_attributed_at,
                    'wonDeals' => count($reqDeals),
                ];
                if ($canViewAmounts) {
                    $itemAmounts = [];
                    foreach ($reqDeals as $d) {
                        $itemAmounts[$d['currency']] = ($itemAmounts[$d['currency']] ?? 0) + $d['amountMinor'];
                    }
                    $item['amountByCurrency'] = $itemAmounts;
                }
                $allItems[] = $item;
            }

            $startIndex = 0;
            if ($cursor !== null && ctype_digit($cursor)) {
                $startIndex = (int) $cursor;
            }
            $pageItems = array_slice($allItems, $startIndex, $limit);
            $nextCursor = ($startIndex + $limit) < count($allItems)
                ? (string) ($startIndex + $limit)
                : null;

            $result = [
                'campaignId' => $campaignId,
                'attempts' => (int) ($deliveryStats->attempts ?? 0),
                'deliveries' => (int) ($deliveryStats->deliveries ?? 0),
                'opens' => null,
                'opensLabel' => 'нет данных',
                'clicks' => (int) ($clickStats->clicks ?? 0),
                'uniqueRecipients' => (int) ($clickStats->unique_recipients ?? 0),
                'requests' => count($filteredRequests),
                'deals' => count($wonDealsById),
                'items' => $pageItems,
                'nextCursor' => $nextCursor,
                'filters' => [
                    'from' => $fromTs,
                    'until' => $untilTs,
                    'channel' => $channel,
                ],
                'diagnostics' => $diagnostics,
            ];

            if ($canViewAmounts) {
                $result['revenueByCurrency'] = $revenueByCurrency;
            }

            return $result;
        });
    }

    private function isConsentRevokedOrSuppressed(
        string $companyId,
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
    ): bool {
        $db = $this->database->connection();

        $consent = $db->selectOne(
            'SELECT revoked_at
             FROM sales.marketing_consents
             WHERE company_id = ? AND recipient_id = ? AND list_id = ?
             LIMIT 1',
            [$companyId, $recipientId, $listId],
        );

        if ($consent !== null && $consent->revoked_at !== null) {
            return true;
        }

        $evidence = $db->selectOne(
            'SELECT action
             FROM sales.consent_evidence
             WHERE company_id = ? AND recipient_id = ? AND list_id = ? AND channel = ? AND purpose = ?
             ORDER BY effective_at DESC, id DESC
             LIMIT 1',
            [$companyId, $recipientId, $listId, $channel, $purpose],
        );

        return $evidence !== null && (string) $evidence->action === 'revoke';
    }

    /** @return array<string, mixed> */
    private function emptyReport(
        string $campaignId,
        ?string $fromTs,
        ?string $untilTs,
        ?string $channel,
        bool $canViewAmounts,
    ): array {
        $result = [
            'campaignId' => $campaignId,
            'attempts' => 0,
            'deliveries' => 0,
            'opens' => null,
            'opensLabel' => 'нет данных',
            'clicks' => 0,
            'uniqueRecipients' => 0,
            'requests' => 0,
            'deals' => 0,
            'items' => [],
            'nextCursor' => null,
            'filters' => [
                'from' => $fromTs,
                'until' => $untilTs,
                'channel' => $channel,
            ],
            'diagnostics' => [],
        ];
        if ($canViewAmounts) {
            $result['revenueByCurrency'] = [];
        }

        return $result;
    }

    private function parseTimestamp(string $value): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable) {
            throw SalesProblems::invalidInput('Invalid timestamp format.');
        }
    }
}
