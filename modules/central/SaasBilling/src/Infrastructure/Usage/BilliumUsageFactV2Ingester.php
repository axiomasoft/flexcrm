<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Usage;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Envelopes\UsageFactV2;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Platform\Data\Installation\PlatformReceipt;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Contracts\UsageAttribution;
use Billium\Usage\Data\AttributionSnapshot;
use Billium\Usage\Data\Commands\RecordSourceCompleteness;
use Billium\Usage\Data\SourceCompleteness;
use Billium\Usage\Enums\CompletenessStatus;
use Billium\Usage\Internal\DatabaseUsage;
use Brick\Math\BigInteger;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\SaasBilling\Domain\WindowClosureAttestation;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;

final readonly class BilliumUsageFactV2Ingester
{
    public function __construct(
        private DatabaseManager $databases,
        private OperationRunner $runner,
        private CallerContext $callers,
        private BilliumOptions $options,
        private RlsContextScopePort $rls,
        private JcsCanonicalizer $jcs,
        private UsageFactV2Mapper $mapper,
        private SourceCompletenessIntake $completeness,
    ) {}

    public function ingest(BillableLine $line, string $source): string
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        if (!in_array($source, $caller->sourceAuthorities, true)) {
            throw new LogicException('Caller has no grant for this Tariffler usage source.');
        }
        $payload = $this->jcs->canonicalize($line->payload, zeroFloat: true);
        if (!hash_equals($line->digest, hash('sha256', $payload))) {
            throw new LogicException('Tariffler billable line payload digest differs from its outbox digest.');
        }
        $values = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            'schema' => 'tariffler.billable-line.v1', 'space' => $line->spaceId, 'window_id' => $line->windowId,
            'out_seq' => $line->outSeq, 'fact_id' => $line->factId, 'export_revision' => $line->exportRevision,
            'mapping_ref' => $line->mappingRef, 'quantity' => $line->quantity,
        ];
        foreach ($expected as $key => $value) {
            if (($values[$key] ?? null) !== $value) {
                throw new LogicException('Tariffler billable line differs from its outbox identity.');
            }
        }
        $codec = Codec::forRevision(UsageFactV2Mapper::SPEC);
        $previous = $this->previousDigest($caller, $source, $line, $values['predecessor_digest'] ?? null);
        $fact = $this->encode($codec, $values, $caller->sellerRef, $source, $line->outboxId, $line->digest, $previous);
        $mapping = $values['commercial_mapping'];
        $snapshot = new AttributionSnapshot(
            $caller->sellerRef,
            $fact->attribution,
            $line->mappingRef,
            UsageFactV2Mapper::instant($mapping['validFrom'] ?? $mapping['periodStart'] ?? null),
            UsageFactV2Mapper::instant($mapping['validUntil'] ?? $mapping['periodEnd'] ?? null),
            $mapping['periodRef'],
            UsageFactV2Mapper::instant($mapping['periodStart']),
            UsageFactV2Mapper::instant($mapping['periodEnd']),
        );
        // Pin the attribution to this immutable outbox line for this invocation only.
        $attribution = new class ($caller, $fact->digest, $snapshot) implements UsageAttribution {
            public function __construct(private readonly Caller $caller, private readonly string $digest, private readonly AttributionSnapshot $snapshot) {}

            public function resolve(Caller $caller, UsageFactV2 $fact): ?AttributionSnapshot
            {
                return $caller == $this->caller && hash_equals($this->digest, $fact->digest) ? $this->snapshot : null;
            }
        };
        $usage = new DatabaseUsage($this->databases, $this->runner, $this->callers, $attribution, $codec, $this->options);
        $receipt = $usage->submitUsageFact($fact);
        if (!in_array($receipt->result, ['accepted', 'duplicate'], true) || !hash_equals($fact->digest, $receipt->factDigest)) {
            throw new LogicException('Billium did not commit the expected usage fact.');
        }

        return $receipt->receiptRef;
    }

    /** @param array{payload_jcs: string, signature_ed25519: string} $closure */
    public function observe(Caller $caller, BillableWindow $window, WindowClosureAttestation $proof, array $closure): int
    {
        $observationId = $this->recordObservation($caller, $window, $proof, $closure);
        $this->recordCompleteness($caller, $proof->claims['source_ref'], $proof, $observationId);

        return $observationId;
    }

    /** @param array<string, mixed> $line */
    public function encode(Codec $codec, array $line, string $seller, string $source, string $outboxId, string $digest, ?string $previous): UsageFactV2
    {
        $body = $this->mapper->map($line, $seller, $source, $outboxId, $digest, $previous);
        $body['digest'] = $codec->digest($body);
        $fact = $codec->decode($codec->canonicalize($body));
        if (!$fact instanceof UsageFactV2) {
            throw new LogicException('Billium did not decode usage.fact.v2.');
        }

        return $fact;
    }

    private function previousDigest(Caller $caller, string $source, BillableLine $line, ?string $predecessor): ?string
    {
        if ($line->exportRevision === '1' && $predecessor === null) {
            return null;
        }
        $revision = BigInteger::of($line->exportRevision)->minus(1)->toInt();
        $row = $this->rls->read($caller->installationRef, $caller->sellerRef, $caller->environment, null,
            static fn (Connection $db) => $db->table('billing.billium_usage_fact')->useWritePdo()->where([
                'seller_ref' => $caller->sellerRef, 'environment' => $caller->environment, 'source' => $source,
                'fact_id' => $line->factId, 'revision' => $revision,
            ])->selectRaw("digest, body #>> '{provenance,sourceDigest}' AS source_digest")->first(),
        );
        if ($row === null || $predecessor === null || !is_string($row->source_digest)
            || !hash_equals('sha256:'.$predecessor, $row->source_digest)) {
            throw new LogicException('Correction has no matching committed Tariffler predecessor.');
        }

        return $row->digest;
    }

    private function recordObservation(Caller $caller, BillableWindow $window, WindowClosureAttestation $proof, array $closure): int
    {
        $claims = $proof->claims;
        $source = $claims['source_ref'];
        unset($claims['key_id']);
        $codec = new Codec;
        $identity = [$caller->installationRef, $caller->sellerRef, $caller->environment, $source, $window->spaceId, $window->id];
        $root = $codec->digest($identity);
        $binding = $codec->digest($claims);
        $command = $codec->digest([...$identity, $claims['generation']]);
        $signedDigest = $codec->digest($closure);
        $scope = new FinancialScope($caller->installationRef, $caller->sellerRef, $caller->environment, 'saas-billing', $source);
        $spec = new OperationSpec(
            'usage.window_closed', $caller->sellerRef, $caller->environment, FinancialMode::RawCustody,
            ModuleOperationClass::ObservedFactRecording, ['platform'], $command, $binding, financialScope: $scope,
        );
        $receipt = $this->runner->run($spec, function (TransactionContext $tx) use ($caller, $window, $claims, $root, $signedDigest, $command, $binding, $closure, $codec): PlatformReceipt {
            $this->runner->assertCurrent($tx, 'platform');
            $db = $this->databases->connection($tx->connectionName());
            $roots = $db->table('billing.billium_feed_observation_root_scope');
            $roots->insertOrIgnore([
                'root_key' => $root, 'channel' => 'tariffler-billable-feed', 'installation_ref' => $caller->installationRef,
                'seller_ref' => $caller->sellerRef, 'environment' => $caller->environment, 'source_authority' => $claims['source_ref'],
                'provider_account_ref' => $window->spaceId, 'root_operation_ref' => $window->id, 'intent_owner_namespace' => 'saas-billing',
                'first_source_lineage' => $claims['manifest_digest'], 'first_partition_ref' => $window->exportPartition, 'first_proof_digest' => $signedDigest,
            ]);
            $scopeId = (clone $roots)->useWritePdo()->where('root_key', $root)->value('id');
            $commands = $db->table('billing.billium_feed_observation_command')->useWritePdo();
            if ($claims['generation'] > 1) {
                $previous = (clone $commands)->where(['scope_id' => $scopeId, 'disposition' => 'received'])
                    ->whereRaw("(payload->>'generation')::integer = ?", [$claims['generation'] - 1])
                    ->first(['payload']);
                $prior = $previous === null ? [] : json_decode($previous->payload, true, flags: JSON_THROW_ON_ERROR);
                if (($prior['manifest_digest'] ?? null) !== $claims['prior_manifest_digest']
                    || BigInteger::of($prior['producer_seq_watermark'])->isGreaterThan($claims['producer_seq_watermark'])) {
                    throw new LogicException('Billium has not observed a continuous signed manifest chain.');
                }
            }
            $id = $commands->insertGetId([
                'installation_ref' => $caller->installationRef, 'command_ref' => $command, 'binding_digest' => $binding,
                'proof_digest' => $signedDigest, 'intent_owner_namespace' => 'saas-billing', 'scope_id' => $scopeId,
                'disposition' => 'received', 'payload' => $codec->canonicalize($claims + $closure),
            ]);

            return new PlatformReceipt('usage.window_observed', ['observation_id' => (int) $id]);
        })->orThrow();

        return $receipt->body['observation_id'];
    }

    private function recordCompleteness(Caller $caller, string $source, WindowClosureAttestation $proof, int $observationId): void
    {
        $payload = [
            'sourceRef' => $source, 'evidenceSeq' => $observationId, 'status' => CompletenessStatus::Complete->value,
            'rangeStartMicros' => (int) $proof->rangeStart->format('Uu'), 'rangeEndMicros' => (int) $proof->rangeEnd->format('Uu'),
            'watermarkMicros' => (int) $proof->rangeEnd->format('Uu'), 'repairOrReplayRef' => null,
        ];
        $evidence = new SourceCompleteness($source, $observationId, CompletenessStatus::Complete, $payload['rangeStartMicros'],
            $payload['rangeEndMicros'], $payload['watermarkMicros'], null, (new Codec)->digest($payload));
        $this->completeness->record(new RecordSourceCompleteness($caller->sellerRef, $caller->environment, $evidence));
    }
}
