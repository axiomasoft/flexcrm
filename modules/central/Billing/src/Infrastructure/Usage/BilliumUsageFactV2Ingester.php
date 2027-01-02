<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Usage;

use Billium\Laravel\ImportedWindow;
use Billium\Laravel\LedgerClient;
use Billium\Laravel\UsageFact;
use Billium\Laravel\UsageSourceClient;
use Billium\Laravel\UsageSourceEvidence;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\Billing\Domain\WindowClosureAttestation;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;

/**
 * Single-seller Rust Billium usage and window completeness ingester.
 *
 * Submits signed canonical `usage.fact.v2` facts through `LedgerClient::submitUsage`
 * and signed window closures / completeness evidence through `UsageSourceClient`.
 * Zero direct SQL against Billium tables.
 */
final readonly class BilliumUsageFactV2Ingester
{
    public function __construct(
        private DatabaseManager $databases,
        private LedgerClient $ledger,
        private UsageSourceClient $sources,
        private JcsCanonicalizer $jcs,
        private UsageFactV2Mapper $mapper,
    ) {}

    public function ingest(
        BillingScope $scope,
        BillableLine $line,
        string $source,
        ?string $previousFactDigest = null,
    ): string {
        BillingScope::assertRoot($this->databases);
        if (!in_array($source, $scope->sourceAuthorities, true)) {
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
        if ($line->exportRevision !== '1' && $previousFactDigest === null) {
            throw new LogicException('Correction has no matching committed Billium predecessor digest.');
        }

        $body = $this->mapper->map($values, $scope->sellerRef, $source, $line->outboxId, $line->digest, $previousFactDigest);
        $body['digest'] = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue($body, zeroFloat: true));
        $bytes = $this->jcs->canonicalizeValue($body, zeroFloat: true);
        $fact = UsageFact::fromCanonicalJson($bytes);
        $receipt = $this->ledger->submitUsage($fact);
        if (!hash_equals($fact->digest, $receipt->factDigest)) {
            throw new LogicException('Billium did not commit the expected usage fact digest.');
        }

        return $receipt->receiptRef;
    }

    /**
     * Submit an independently verified producer window closure to Rust Billium.
     *
     * @param array{payload_jcs: string, signature_ed25519: string} $closure
     * @return array{receiptRef: string, evidenceSeq: string, importedThrough: string}
     */
    public function observe(
        BillableWindow $window,
        WindowClosureAttestation $proof,
        array $closure,
        string $importedThrough,
    ): array {
        BillingScope::assertRoot($this->databases);
        $claims = $proof->claims;
        $signedDigest = hash('sha256', $closure['payload_jcs']);
        $imported = new ImportedWindow(
            payloadJcs: $closure['payload_jcs'],
            signatureEd25519: $closure['signature_ed25519'],
            sourceRef: (string) $claims['source_ref'],
            spaceId: $window->spaceId,
            windowId: $window->id,
            generation: (int) $claims['generation'],
            manifestDigest: (string) $claims['manifest_digest'],
            proofDigest: $signedDigest,
            factCount: (string) $claims['fact_count'],
            importedThrough: $importedThrough,
        );
        $result = $this->sources->observeWindow($imported);

        return [
            'receiptRef' => $result->string('receiptRef'),
            'evidenceSeq' => $result->string('evidenceSeq'),
            'importedThrough' => $result->string('importedThrough'),
        ];
    }

    public function recordCompleteness(string $source, string $evidenceSeq, WindowClosureAttestation $proof): string
    {
        BillingScope::assertRoot($this->databases);
        $startMicros = $proof->rangeStart->format('Uu');
        $endMicros = $proof->rangeEnd->format('Uu');
        $payload = [
            'sourceRef' => $source,
            'evidenceSeq' => (int) $evidenceSeq,
            'status' => 'complete',
            'rangeStartMicros' => (int) $startMicros,
            'rangeEndMicros' => (int) $endMicros,
            'watermarkMicros' => (int) $endMicros,
            'repairOrReplayRef' => null,
        ];
        $digest = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue($payload, zeroFloat: true));

        return $this->sources->recordCompleteness(new UsageSourceEvidence(
            sourceRef: $source,
            evidenceSeq: $evidenceSeq,
            status: 'complete',
            rangeStartMicros: $startMicros,
            rangeEndMicros: $endMicros,
            watermarkMicros: $endMicros,
            repairOrReplayRef: null,
            evidenceDigest: $digest,
        ));
    }
}
