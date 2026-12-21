<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Consumers;

use FlexCrm\Modules\Workflows\Application\Actions\AdvanceSigningPartyAction;
use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Illuminate\Support\Str;

/**
 * Idempotent Workflows consumer for `files.signing.evidence_recorded.v1`.
 *
 * In F9.5, live party transitions remain disabled (F9.2 enables them); this consumer
 * validates, correlates, and deduplicates evidence events against persisted/fixture attempts
 * and reconciles event delivery with status polls sharing the same receiptRef/evidenceRef.
 */
final class SigningEvidenceConsumer
{
    public const string EVENT_TYPE = 'files.signing.evidence_recorded.v1';

    /** @var array<string, array{evidenceRef: string, receiptRef: string, sourceDigest: string, artifactDigest: string, verdict: string, deliveredAt: string, sources: list<string>}> */
    private array $recordedByAttempt = [];

    /**
     * @param array<string, array{companyId: string, envelopeRef: string, attemptRef: string, partyRef: string, profileVersion: int, sourceDigest: string}> $attemptFixtures
     */
    public function __construct(
        private array $attemptFixtures = [],
        private readonly bool $liveTransitionEnabled = false,
    ) {}

    /**
     * Registers an attempt fixture for F9.5 correlation testing.
     *
     * @param array{companyId: string, envelopeRef: string, attemptRef: string, partyRef: string, profileVersion: int, sourceDigest: string} $fixture
     */
    public function registerAttemptFixture(array $fixture): void
    {
        $this->attemptFixtures[$fixture['attemptRef']] = $fixture;
    }

    /**
     * Handles an incoming `files.signing.evidence_recorded.v1` event or reconciled status poll.
     *
     * @param array<string, mixed> $event
     * @return array{status: 'recorded'|'duplicate'|'conflict'|'ignored_unmatched', evidenceRef?: string, partyTransitionTriggered: bool}
     */
    public function consume(string $companyId, array $event, string $source = 'event', ?string $deliveredAt = null): array
    {
        $this->assertNoForbiddenFields($event);

        $envelopeRef = self::requireUuid($event['envelopeRef'] ?? null, 'envelopeRef');
        $evidenceRef = self::requireUuid($event['evidenceRef'] ?? null, 'evidenceRef');
        $attemptRef = self::requireUuid($event['attemptRef'] ?? null, 'attemptRef');
        $receiptRef = self::requireUuid($event['receiptRef'] ?? null, 'receiptRef');
        $partyRef = self::requireUuid($event['partyRef'] ?? null, 'partyRef');
        $sourceDigest = self::requireDigest($event['sourceDigest'] ?? null, 'sourceDigest');
        $artifactDigest = self::requireDigest($event['artifactDigest'] ?? null, 'artifactDigest');
        $verdict = $event['verdict'] ?? null;
        if (!in_array($verdict, ['valid', 'invalid'], true)) {
            throw new InvalidArgumentException('Invalid verdict.');
        }

        $fixture = $this->attemptFixtures[$attemptRef] ?? null;
        if ($fixture === null
            || $fixture['companyId'] !== $companyId
            || $fixture['envelopeRef'] !== $envelopeRef
            || $fixture['partyRef'] !== $partyRef
            || $fixture['sourceDigest'] !== $sourceDigest) {
            return [
                'status' => 'ignored_unmatched',
                'partyTransitionTriggered' => false,
            ];
        }

        $key = $companyId.':'.$attemptRef.':'.$receiptRef;
        $existing = $this->recordedByAttempt[$key] ?? null;
        if ($existing !== null) {
            if ($existing['evidenceRef'] === $evidenceRef
                && $existing['sourceDigest'] === $sourceDigest
                && $existing['artifactDigest'] === $artifactDigest
                && $existing['verdict'] === $verdict) {
                if (!in_array($source, $existing['sources'], true)) {
                    $this->recordedByAttempt[$key]['sources'][] = $source;
                }

                return [
                    'status' => 'duplicate',
                    'evidenceRef' => $existing['evidenceRef'],
                    'partyTransitionTriggered' => false,
                ];
            }

            // Conflicting evidence for the same attempt+receipt: preserve confirmed outcome and flag conflict.
            return [
                'status' => 'conflict',
                'evidenceRef' => $existing['evidenceRef'],
                'partyTransitionTriggered' => false,
            ];
        }

        $this->recordedByAttempt[$key] = [
            'evidenceRef' => $evidenceRef,
            'receiptRef' => $receiptRef,
            'sourceDigest' => $sourceDigest,
            'artifactDigest' => $artifactDigest,
            'verdict' => $verdict,
            'deliveredAt' => $deliveredAt ?? gmdate('Y-m-d\TH:i:s.v\Z'),
            'sources' => [$source],
        ];

        return [
            'status' => 'recorded',
            'evidenceRef' => $evidenceRef,
            'partyTransitionTriggered' => $this->liveTransitionEnabled && $verdict === 'valid',
        ];
    }

    /**
     * @return ?array{evidenceRef: string, receiptRef: string, sourceDigest: string, artifactDigest: string, verdict: string, deliveredAt: string, sources: list<string>}
     */
    public function recordedFor(string $companyId, string $attemptRef, string $receiptRef): ?array
    {
        return $this->recordedByAttempt[$companyId.':'.$attemptRef.':'.$receiptRef] ?? null;
    }

    /**
     * F9.2 live party transition: validates and deduplicates the Files evidence event,
     * and when `liveTransitionEnabled` is true and verdict is `valid`, advances the party
     * inside Workflows' local transaction via `AdvanceSigningPartyAction`.
     *
     * @param array<string, mixed> $event
     * @return array{
     *     status: 'recorded'|'duplicate'|'conflict'|'ignored_unmatched',
     *     evidenceRef?: string,
     *     partyTransitionTriggered: bool,
     *     transition?: array{applied: bool, attemptRef: string, attemptState: string, partyId: string, partyState: string, envelopeRef: string, envelopeState: string, nextPartyId: ?string}
     * }
     */
    public function consumeAndAdvance(
        ConnectionInterface $db,
        string $companyId,
        array $event,
        string $operationId,
        string $sourceRevisionId,
        AdvanceSigningPartyAction $advanceAction = new AdvanceSigningPartyAction(),
        string $source = 'event',
        ?string $deliveredAt = null,
    ): array {
        $result = $this->consume($companyId, $event, $source, $deliveredAt);
        if (!$result['partyTransitionTriggered'] || !isset($result['evidenceRef'])) {
            return $result;
        }

        $transition = $advanceAction->execute(
            db: $db,
            companyId: $companyId,
            input: new AdvanceSigningPartyInput(
                envelopeId: (string) $event['envelopeRef'],
                partyId: (string) $event['partyRef'],
                attemptId: (string) $event['attemptRef'],
                operationId: $operationId,
                sourceRevisionId: $sourceRevisionId,
                sourceDigest: (string) $event['sourceDigest'],
                outcome: 'confirmed',
                evidenceId: $result['evidenceRef'],
            ),
        );

        $result['transition'] = $transition;
        return $result;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function assertNoForbiddenFields(array $event): void
    {
        foreach (['fileBytes', 'content', 'email', 'phone', 'fullName', 'passport', 'snils', 'inn'] as $forbidden) {
            if (array_key_exists($forbidden, $event)) {
                throw new InvalidArgumentException('Forbidden personal or file content field in signing evidence event: '.$forbidden);
            }
        }
    }

    private static function requireUuid(mixed $value, string $field): string
    {
        if (!is_string($value) || !Str::isUuid($value)) {
            throw new InvalidArgumentException('Invalid '.$field.'.');
        }

        return strtolower($value);
    }

    private static function requireDigest(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid '.$field.'.');
        }

        return $value;
    }
}
