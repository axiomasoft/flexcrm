<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Usage;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Brick\Math\BigInteger;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosurePort;
use FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Storage\StreamStore;

final readonly class BillableFeedRelayAdapter implements UsageRelayPort
{
    private const string OWNER = 'saas-billing';

    public function __construct(
        private DatabaseManager $databases,
        private Repository $config,
        private ClockInterface $clock,
        private CallerContext $callers,
        private BillableFeed $feed,
        private BillableWindowClosurePort $closures,
        private Ed25519WindowClosureVerifier $verifier,
        private BilliumUsageFactV2Ingester $ingester,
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
        $this->caller($window);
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
        $this->caller($window);
        $this->assertLine($window, $line);

        return $this->ingester->ingest($line, $window->billiumSource->externalId);
    }

    public function acknowledge(object $window, object $line, string $receipt): void
    {
        $this->assertIdle();
        $this->caller($window);
        $this->assertLine($window, $line);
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

    private function caller(BillableWindow $window): Caller
    {
        $caller = $this->callers->current();
        if ($window->seller?->externalId !== $caller->sellerRef || $window->environment !== $caller->environment
            || !in_array($window->billiumSource?->externalId, $caller->sourceAuthorities, true)
            || !in_array(self::OWNER, $caller->intentOwnerNamespaces, true)) {
            throw new LogicException('Authenticated Billium caller cannot relay this Tariffler window.');
        }

        return $caller;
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
