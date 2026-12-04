<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;

/**
 * Fenced outbox consumer (`S06`) handling `files.legal_hold.released.v1`:
 * transitions previously quarantined `blocked_by_legal_hold` 152-FZ erasure items
 * back to `pending_eval` when no other active LegalHold blocks them.
 */
final readonly class LegalHoldReleasedReevalConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.legal_hold_released_reeval';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(private ErasureJobRepository $erasureJobs) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'files.legal_hold.released')) {
            return;
        }

        $payload = $envelope->payload;
        $holdId = (string) ($payload['legal_hold_id'] ?? $payload['hold_id'] ?? $envelope->originScopeId);
        if (preg_match(self::UUID_PATTERN, $holdId) !== 1) {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: 'files.legal_hold.released.v1 requires a valid legal_hold_id UUID.',
            );
        }

        $_ = $this->erasureJobs->requeueBlockedItemsOnHoldReleased($envelope->accountId, strtolower($holdId));
    }
}
