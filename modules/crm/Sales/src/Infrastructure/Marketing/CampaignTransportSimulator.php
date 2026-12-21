<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Marketing;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Deterministic test-only campaign transport simulator.
 * Live transport and external SMS dispatch remain closed in F7.5.
 */
final class CampaignTransportSimulator
{
    /** @var array<string, array{attemptId: string, state: string, receiptDigest: string, errorCode: ?string, submissions: int}> */
    private array $ledger = [];

    /** @var array<string, string> */
    private array $scriptedModes = [];

    private string $defaultMode = 'accept';

    /** @var list<array{attemptId: string, recipientId: string, channel: string, templateRevisionId: string, variables: array<string, string>}> */
    private array $dispatched = [];

    public function setDefaultMode(string $mode): void
    {
        $this->defaultMode = $mode;
    }

    /**
     * Script a deterministic outcome for a specific attemptId or recipientId:
     * 'accept' | 'deliver' | 'reject' | 'uncertain' | 'crash_after_accept'
     */
    public function scriptOutcome(string $attemptOrRecipientId, string $mode): void
    {
        $this->scriptedModes[strtolower($attemptOrRecipientId)] = $mode;
    }

    public function reset(): void
    {
        $this->ledger = [];
        $this->scriptedModes = [];
        $this->defaultMode = 'accept';
        $this->dispatched = [];
    }

    /**
     * Local preview/test send on the simulator without touching real recipients or live transport.
     *
     * @param array<string, string> $variables
     * @return array<string, mixed>
     */
    public function previewTest(
        string $campaignId,
        string $channel,
        string $templateRevisionId,
        string $fixtureId,
        array $variables = [],
    ): array {
        $safeVars = $this->sanitizeVariables($variables);
        $previewBody = sprintf(
            '[SIMULATOR:%s] template=%s fixture=%s vars=%s',
            $channel,
            $templateRevisionId,
            $fixtureId,
            json_encode($safeVars, JSON_THROW_ON_ERROR),
        );

        $result = [
            'mode' => 'simulator_test',
            'campaignId' => strtolower($campaignId),
            'channel' => $channel,
            'templateRevisionId' => strtolower($templateRevisionId),
            'fixtureId' => $fixtureId,
            'liveTransportBlocked' => true,
            'previewBody' => $previewBody,
            'unsubscribeIncluded' => true,
        ];

        if ($channel === 'sms') {
            $result['smsParts'] = max(1, (int) ceil(strlen($previewBody) / 160));
            $result['smsLiveBlocked'] = true;
        }

        return $result;
    }

    /**
     * Submit a single delivery attempt to the simulator (called OUTSIDE DB transactions).
     *
     * @param array<string, string> $variables
     * @return array{state: 'accepted'|'delivered'|'failed'|'uncertain', receiptDigest: string, errorCode: ?string, crashedAfterAccept: bool}
     */
    public function submit(
        string $attemptId,
        string $recipientId,
        string $channel,
        string $templateRevisionId,
        array $variables = [],
    ): array {
        if ($channel === 'sms') {
            throw SalesProblems::fromCode(
                'sms_transport_closed',
                422,
                'Live SMS transport is closed; only local simulator preview is permitted.',
            );
        }

        $key = strtolower($attemptId);
        if (isset($this->ledger[$key])) {
            $existing = $this->ledger[$key];
            return [
                'state' => $existing['state'],
                'receiptDigest' => $existing['receiptDigest'],
                'errorCode' => $existing['errorCode'],
                'crashedAfterAccept' => false,
            ];
        }

        $mode = $this->scriptedModes[$key]
            ?? $this->scriptedModes[strtolower($recipientId)]
            ?? $this->defaultMode;

        $digest = hash('sha256', $key.':'.$channel.':'.$templateRevisionId.':'.$mode);
        $this->dispatched[] = [
            'attemptId' => $key,
            'recipientId' => strtolower($recipientId),
            'channel' => $channel,
            'templateRevisionId' => strtolower($templateRevisionId),
            'variables' => $this->sanitizeVariables($variables),
        ];

        if ($mode === 'crash_after_accept') {
            $this->ledger[$key] = [
                'attemptId' => $key,
                'state' => 'accepted',
                'receiptDigest' => $digest,
                'errorCode' => null,
                'submissions' => 1,
            ];
            return [
                'state' => 'uncertain',
                'receiptDigest' => $digest,
                'errorCode' => 'worker_crash_after_accept',
                'crashedAfterAccept' => true,
            ];
        }

        $state = match ($mode) {
            'deliver' => 'delivered',
            'reject' => 'failed',
            'uncertain' => 'uncertain',
            default => 'accepted',
        };
        $errorCode = $state === 'failed' ? 'simulator_rejected' : ($state === 'uncertain' ? 'simulator_timeout' : null);

        $this->ledger[$key] = [
            'attemptId' => $key,
            'state' => $state,
            'receiptDigest' => $digest,
            'errorCode' => $errorCode,
            'submissions' => 1,
        ];

        return [
            'state' => $state,
            'receiptDigest' => $digest,
            'errorCode' => $errorCode,
            'crashedAfterAccept' => false,
        ];
    }

    /**
     * Reconcile an attempt by its original attemptId.
     * Returns null only when the simulator authoritatively has no record of this attemptId.
     *
     * @return ?array{state: 'accepted'|'delivered'|'failed'|'uncertain', receiptDigest: string, errorCode: ?string}
     */
    public function reconcile(string $attemptId): ?array
    {
        $key = strtolower($attemptId);
        if (!isset($this->ledger[$key])) {
            return null;
        }
        $entry = $this->ledger[$key];

        return [
            'state' => $entry['state'],
            'receiptDigest' => $entry['receiptDigest'],
            'errorCode' => $entry['errorCode'],
        ];
    }

    public function submissionCount(string $attemptId): int
    {
        return $this->ledger[strtolower($attemptId)]['submissions'] ?? 0;
    }

    /**
     * @return list<array{attemptId: string, recipientId: string, channel: string, templateRevisionId: string, variables: array<string, string>}>
     */
    public function dispatched(): array
    {
        return $this->dispatched;
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, string>
     */
    private function sanitizeVariables(array $variables): array
    {
        $safe = [];
        foreach ($variables as $k => $v) {
            if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $k) === 1) {
                $safe[$k] = trim(strip_tags($v));
            }
        }

        return $safe;
    }
}
