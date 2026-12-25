<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Usage;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Brick\Math\BigInteger;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Storage\StreamStore;

final readonly class BillableFeedRelayAdapter implements UsageRelay
{
    private const string OWNER = 'saas-billing';

    private const string READER_V2 = 'v2';

    private const string READER_LEGACY = 'legacy';

    private const string ACK_V2 = 'v2';

    private const string ACK_LEGACY = 'legacy';

    public function __construct(
        private DatabaseManager $databases,
        private Repository $config,
        private ClockInterface $clock,
        private CallerContext $callers,
        private BillableFeed $feed,
        private BillableWindowClosure $closures,
        private Ed25519WindowClosureVerifier $verifier,
        private BilliumUsageFactV2Ingester $ingester,
        private ?BillableFeedV2 $feedV2 = null,
    ) {}

    public function assertIdle(): void
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
    }

    public function window(string $spaceId, string $windowId): BillableWindow
    {
        if ($spaceId !== $this->config->get('tariffler.space_id')
            || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $windowId) !== 1) {
            throw new InvalidArgumentException('Billable window is outside the configured Tariffler space.');
        }
        $db = $this->central();
        if ($this->readerMode() === self::READER_V2) {
            $caller = $this->callers->current();
            if (!in_array(self::OWNER, $caller->intentOwnerNamespaces, true)) {
                throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
            }
            $feedV2 = $this->requireFeedV2();
            $seller = new Ref(
                (string) $this->config->get('tariffler.seller_namespace', 'flexcrm'),
                (string) $this->config->get('tariffler.seller_type', 'seller'),
                $caller->sellerRef,
            );
            $sourceNamespace = (string) $this->config->get('tariffler.billium_source_namespace', 'flexcrm');
            $sourceType = (string) $this->config->get('tariffler.billium_source_type', 'source');
            $lastDenied = null;
            foreach ($caller->sourceAuthorities as $sourceAuthority) {
                if ($sourceAuthority === '') {
                    continue;
                }
                $scope = new FeedScope(
                    $spaceId,
                    $caller->installationRef,
                    $seller,
                    $caller->environment,
                    new Ref($sourceNamespace, $sourceType, $sourceAuthority),
                );
                try {
                    $boundary = $feedV2->openWindow($scope, $windowId);
                } catch (FeedAccessDenied $denied) {
                    $lastDenied = $denied;
                    continue;
                }
                $this->caller($boundary->window);

                return $boundary->window;
            }
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.', 0, $lastDenied);
        }

        $through = $db->table('entitlements.trf_outbox_sequences')->select('out_through')
            ->whereColumn('space_id', 'w.space_id')->whereColumn('window_id', 'w.id');
        $row = $db->table('entitlements.trf_stream_windows as w')->useWritePdo()
            ->where(['w.space_id' => $spaceId, 'w.id' => $windowId])->select('w.*')->addSelect(['out_through' => $through])->first();
        if ($row === null) {
            throw new InvalidArgumentException('Unknown Tariffler window.');
        }
        $window = StreamStore::window($row, (string) ($row->out_through ?? '0'));
        $this->caller($window);

        return $window;
    }

    public function completed(object $window): bool
    {
        return $window->status === 'sealed' && $window->generation > 0 && $this->hasCursor($window, $window->generation, $window->outThrough);
    }

    public function position(object $window): string
    {
        if ($this->readerMode() === self::READER_V2) {
            $caller = $this->caller($window);
            $scope = $this->scope($window, $caller);
            try {
                $position = $this->requireFeedV2()->position($scope, $this->boundary($window, $scope));
            } catch (FeedAccessDenied $denied) {
                throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.', 0, $denied);
            }
            if ($position->status === FeedPositionStatus::Conflict) {
                throw new LogicException('Tariffler has conflicting delivery evidence.');
            }

            return $position->confirmedThrough;
        }

        $row = $this->outbox($window)->where('out_seq', '<=', $window->outThrough)
            ->where(static fn (Builder $query) => $query->whereNull('ack_receipt')->orWhere('ack_conflicted', true)
                ->orWhereRaw('ack_digest IS DISTINCT FROM digest'))
            ->orderBy('out_seq')->first(['out_seq', 'ack_conflicted']);
        if ($row?->ack_conflicted === true) {
            throw new LogicException('Tariffler has conflicting delivery evidence.');
        }

        return $row === null ? $window->outThrough : (string) BigInteger::of($row->out_seq)->minus(1);
    }

    public function poll(object $window, string $after): array
    {
        $caller = $this->caller($window);
        if ($this->readerMode() === self::READER_V2) {
            $scope = $this->scope($window, $caller);
            try {
                $page = $this->requireFeedV2()->readPage($scope, $this->boundary($window, $scope), $after, BillableFeedV2::MAX_PAGE_LIMIT);
            } catch (FeedAccessDenied $denied) {
                throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.', 0, $denied);
            }
            if ($page->hasPhysicalGap() && $page->lines === []) {
                throw new LogicException('The Tariffler feed has a producer sequence gap.');
            }

            return array_map(
                static fn (BillableLine $line): array => ['sequence' => $line->outSeq, 'line' => $line],
                $page->lines,
            );
        }

        $page = [];
        foreach ($this->feed->readAfter($window, $after, 100) as $line) {
            if (BigInteger::of($line->outSeq)->isGreaterThan($window->outThrough)) {
                break;
            }
            $page[] = ['sequence' => $line->outSeq, 'line' => $line];
        }

        return $page;
    }

    public function ingest(object $window, object $line): string
    {
        $caller = $this->caller($window);
        $this->assertLine($window, $line);
        if ($this->ackMode() === self::ACK_V2) {
            $scope = $this->scope($window, $caller);
            $verified = $this->verifySourceBeforeIngest($window, $scope, $line);
            if ($verified['receipt'] !== null) {
                return $verified['receipt'];
            }

            return $this->ingester->ingest($verified['line'], $window->billiumSource->externalId);
        }

        return $this->ingester->ingest($line, $window->billiumSource->externalId);
    }

    public function acknowledge(object $window, object $line, string $receipt): void
    {
        $this->assertIdle();
        $caller = $this->caller($window);
        $this->assertLine($window, $line);
        if ($this->ackMode() === self::ACK_V2) {
            $scope = $this->scope($window, $caller);
            $request = new FeedAcknowledgementRequest($line->outboxId, $line->outSeq, $line->digest, $receipt);
            try {
                $result = $this->requireFeedV2()->acknowledge($scope, $this->boundary($window, $scope), $request);
            } catch (FeedAccessDenied $denied) {
                throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.', 0, $denied);
            }
            if ($result->outcome === FeedAckOutcome::LineNotFound) {
                throw new LogicException('Tariffler source line is missing for acknowledgement.');
            }
            if ($result->outcome === FeedAckOutcome::Conflict) {
                throw new LogicException(
                    'Tariffler acknowledgement conflicts with its committed Billium receipt: '.($result->reason ?? 'delivery_conflict'),
                );
            }
            if ($result->committedDigest === null || !hash_equals($line->digest, $result->committedDigest)
                || $result->committedReceiptRef === null || !hash_equals($receipt, $result->committedReceiptRef)) {
                throw new LogicException('Tariffler acknowledgement conflicts with its committed Billium receipt.');
            }

            return;
        }

        if ($this->config->get('tariffler.billable_feed_ack_v2_stopped', false) !== true) {
            throw new LogicException('Legacy acknowledgement requires explicit confirmation that the V2 writer is stopped.');
        }

        $query = $this->outbox($window)->where(['id' => $line->outboxId, 'out_seq' => $line->outSeq, 'digest' => $line->digest]);
        (clone $query)->whereNull('ack_receipt')->where('ack_conflicted', false)
            ->update(['ack_digest' => $line->digest, 'ack_receipt' => $receipt]);
        if (!(clone $query)->where(['ack_digest' => $line->digest, 'ack_receipt' => $receipt, 'ack_conflicted' => false])->exists()) {
            throw new LogicException('Tariffler acknowledgement conflicts with its committed Billium receipt.');
        }
    }

    public function closure(object $window): ?array
    {
        $this->assertIdle();
        $caller = $this->caller($window);
        $current = $this->window($window->spaceId, $window->id);
        if ($current->outThrough !== $window->outThrough || $this->position($current) !== $current->outThrough) {
            return null;
        }

        // An older generation can have sealed before a worker crash and before a correction reopened the window.
        for ($generation = 1; $generation <= $current->generation; $generation++) {
            $manifest = $this->feed->manifest($current, $generation) ?? throw new LogicException('Missing sealed Tariffler manifest.');
            if (!$this->hasCursor($current, $generation, $manifest->outThrough)) {
                break;
            }
        }

        return $this->closures->close($window->spaceId, $window->id, $caller->installationRef, $caller->sellerRef,
            $caller->environment, $window->billiumSource->externalId, $this->clock->now(), $generation <= $current->generation ? $generation : null);
    }

    public function observe(object $window, array $closure, string $position): array
    {
        $this->assertIdle();
        $caller = $this->caller($window);
        $source = $window->billiumSource->externalId;
        $proof = $this->verifier->verify($closure);
        $claims = $proof->claims;
        $watermark = $claims['producer_seq_watermark'];
        $proof->assertDestination($window->spaceId, $window->id, $caller->installationRef, $caller->sellerRef, $caller->environment, $source);
        if (BigInteger::of($watermark)->isGreaterThan($position) || $position !== $this->position($window)) {
            throw new LogicException('The signed closure is ahead of the imported producer watermark.');
        }
        $manifest = $this->feed->manifest($window, $claims['generation']);
        if ($manifest === null || $manifest->digest !== $claims['manifest_digest'] || $manifest->priorDigest !== $claims['prior_manifest_digest']
            || $manifest->billsCount !== $claims['fact_count'] || $manifest->outThrough !== $watermark
            || $proof->rangeStart != $window->startsAt || $proof->rangeEnd != $window->endsAt || $proof->completeAt > $this->clock->now()) {
            throw new LogicException('The closure does not match the imported native window manifest.');
        }

        $observationId = $this->ingester->observe($caller, $window, $proof, $closure);

        return ['observation_id' => $observationId, 'generation' => $claims['generation'], 'watermark' => $watermark];
    }

    public function checkpoint(object $window, array $receipt): void
    {
        $this->assertIdle();
        $identity = $this->cursorIdentity($window, $receipt['generation']);
        $checkpoints = $this->checkpoints();
        $values = ['watermark' => $receipt['watermark'], 'observation_id' => $receipt['observation_id']];
        $checkpoints->insertOrIgnore($identity + $values);
        if (!$checkpoints->where($identity + $values)->exists()) {
            throw new LogicException('The relay checkpoint conflicts with its Billium observation.');
        }
    }

    private function hasCursor(BillableWindow $window, int $generation, string $watermark): bool
    {
        $checkpoint = $this->checkpoints()->where($this->cursorIdentity($window, $generation))->first(['watermark']);
        if ($checkpoint === null) {
            return false;
        }
        if ((string) $checkpoint->watermark !== $watermark) {
            throw new LogicException('The native manifest watermark differs from the committed relay checkpoint.');
        }

        return true;
    }

    /** @return array<string, int|string> */
    private function cursorIdentity(BillableWindow $window, int $generation): array
    {
        $caller = $this->caller($window);

        return [
            'installation_ref' => $caller->installationRef, 'seller_ref' => $caller->sellerRef,
            'environment' => $caller->environment, 'source_ref' => $window->billiumSource->externalId,
            'space_id' => $window->spaceId, 'window_id' => $window->id, 'generation' => $generation,
        ];
    }

    private function checkpoints(): Builder
    {
        return $this->central()->table('entitlements.cp_billable_feed_checkpoints')->useWritePdo();
    }

    private function readerMode(): string
    {
        $mode = $this->config->get('tariffler.billable_feed_reader', self::READER_V2);
        if ($mode !== self::READER_V2 && $mode !== self::READER_LEGACY) {
            throw new InvalidArgumentException('Unsupported BillableFeed reader mode.');
        }

        return $mode;
    }

    private function ackMode(): string
    {
        $mode = $this->config->get('tariffler.billable_feed_ack', self::ACK_V2);
        if ($mode !== self::ACK_V2 && $mode !== self::ACK_LEGACY) {
            throw new InvalidArgumentException('Unsupported BillableFeed acknowledgement mode.');
        }

        return $mode;
    }

    /** @return array{line: BillableLine, receipt: ?string} */
    private function verifySourceBeforeIngest(BillableWindow $window, FeedScope $scope, BillableLine $line): array
    {
        if (BigInteger::of($line->outSeq)->isLessThanOrEqualTo(0)
            || BigInteger::of($line->outSeq)->isGreaterThan($window->outThrough)
            || !hash_equals(hash('sha256', $line->payload), $line->digest)) {
            throw new LogicException('Tariffler source line does not match the authorized window state.');
        }

        $after = (string) BigInteger::of($line->outSeq)->minus(1);
        try {
            $page = $this->requireFeedV2()->readPage($scope, $this->boundary($window, $scope), $after, 1);
        } catch (FeedAccessDenied $denied) {
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.', 0, $denied);
        }

        $authoritative = $page->lines[0] ?? null;
        if ($page->hasPhysicalGap() || $authoritative === null
            || $authoritative->outboxId !== $line->outboxId
            || $authoritative->outSeq !== $line->outSeq
            || !hash_equals($authoritative->digest, $line->digest)
            || !hash_equals($authoritative->payload, $line->payload)) {
            throw new LogicException('Tariffler source line does not match the authorized window state.');
        }

        $db = $this->central();
        $scopeDigest = $scope->digest();
        $existing = $db->table('entitlements.trf_delivery_receipts')->useWritePdo()
            ->where(['space_id' => $window->spaceId, 'scope_digest' => $scopeDigest, 'outbox_id' => $authoritative->outboxId])
            ->first(['committed_digest', 'receipt_ref', 'conflicted', 'conflict_reason']);
        if ($existing !== null) {
            if ((bool) $existing->conflicted) {
                throw new LogicException(
                    'Tariffler has conflicting delivery evidence: '.($existing->conflict_reason ?? 'delivery_conflict'),
                );
            }
            if ($existing->receipt_ref === null || !hash_equals((string) $existing->committed_digest, $authoritative->digest)) {
                throw new LogicException('Tariffler has conflicting delivery evidence.');
            }

            return ['line' => $authoritative, 'receipt' => (string) $existing->receipt_ref];
        }

        if (BigInteger::of($authoritative->exportRevision)->isGreaterThan(1)) {
            $predecessorRevision = (string) BigInteger::of($authoritative->exportRevision)->minus(1);
            $predecessor = $this->outbox($window)
                ->where('source_ref', $authoritative->source->key())
                ->where('fact_id', $authoritative->factId)
                ->where('export_revision', $predecessorRevision)
                ->first(['id']);
            if ($predecessor !== null) {
                $predecessorAcked = $db->table('entitlements.trf_delivery_receipts')->useWritePdo()
                    ->where(['space_id' => $window->spaceId, 'scope_digest' => $scopeDigest, 'outbox_id' => $predecessor->id])
                    ->where('conflicted', false)
                    ->whereNotNull('receipt_ref')
                    ->exists();
                if (!$predecessorAcked) {
                    throw new LogicException('Tariffler predecessor revision is not acknowledged yet.');
                }
            }
        }

        return ['line' => $authoritative, 'receipt' => null];
    }

    private function requireFeedV2(): BillableFeedV2
    {
        $feedV2 = $this->feedV2 ?? ($this->feed instanceof BillableFeedV2 ? $this->feed : null);
        if ($feedV2 === null) {
            throw new LogicException('BillableFeedV2 reader is required.');
        }

        return $feedV2;
    }

    private function scope(BillableWindow $window, Caller $caller): FeedScope
    {
        if ($window->seller === null || $window->billiumSource === null) {
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
        }

        return new FeedScope(
            $window->spaceId,
            $caller->installationRef,
            $window->seller,
            $caller->environment,
            $window->billiumSource,
        );
    }

    private function boundary(BillableWindow $window, FeedScope $scope): FeedBoundary
    {
        return new FeedBoundary(
            $window,
            $scope->digest(),
            $window->outThrough,
            $window->generation,
            $window->status,
        );
    }

    private function caller(BillableWindow $window): Caller
    {
        $caller = $this->callers->current();
        $this->assertAllowedInstallation($caller->installationRef);
        if ($window->seller?->externalId !== $caller->sellerRef || $window->environment !== $caller->environment
            || !in_array($window->billiumSource?->externalId, $caller->sourceAuthorities, true)
            || !in_array(self::OWNER, $caller->intentOwnerNamespaces, true)) {
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
        }

        return $caller;
    }

    private function assertAllowedInstallation(string $installationRef): void
    {
        $allowed = $this->config->get('tariffler.billable_feed_allowed_installations', []);
        if ($installationRef === '' || !is_array($allowed) || $allowed === []) {
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
        }
        foreach ($allowed as $entry) {
            if (is_string($entry) && $entry !== '' && hash_equals($entry, $installationRef)) {
                return;
            }
        }

        throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
    }

    private function central(): PostgresConnection
    {
        $db = $this->databases->connection('central');
        if (!$db instanceof PostgresConnection || $db->getConfig('username') !== 'cp_worker'
            || $db->scalar("SELECT session_user = 'cp_worker' AND current_user = session_user
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NULL", [], false) !== true) {
            throw new LogicException('Tariffler relay requires a restricted PostgreSQL 19 central worker connection.');
        }

        return $db;
    }

    private function outbox(BillableWindow $window): Builder
    {
        return $this->central()->table('entitlements.trf_outbox')->useWritePdo()
            ->where(['space_id' => $window->spaceId, 'window_id' => $window->id]);
    }

    private function assertLine(BillableWindow $window, BillableLine $line): void
    {
        if ($line->spaceId !== $window->spaceId || $line->windowId !== $window->id) {
            throw new LogicException('Tariffler line belongs to another window.');
        }
    }
}
