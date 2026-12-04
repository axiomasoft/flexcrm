<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use JsonException;

/**
 * Validates arithmetic totals, canonicalizes under RFC 8785 JCS (rejecting duplicate JSON keys
 * and floating-point values, S02), signs `documentJcsSha256`, and persists `core.finance.document_ready.v1`
 * into the transactional Outbox inside `Tx1` (S05).
 */
final readonly class FinanceDocumentOutboxBridge
{
    /**
     * @param Closure(EventEnvelope): void $outboxWriter Transactional `Tx1` outbox writer callback
     */
    public function __construct(
        private Closure $outboxWriter,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Publishes a verified `FinanceDocumentReadyV1` into the transactional Outbox.
     */
    #[\NoDiscard]
    public function publish(
        FinanceDocumentReadyV1 $document,
        DateTimeImmutable $occurredAt,
        string $actorId,
        string $activeRoleId,
        string $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    ): EventEnvelope {
        $unsignedCanonicalJson = $this->canonicalizeStrictNoDuplicates($document->toUnsignedDocumentArray());
        $computedDocSha256 = hash('sha256', $unsignedCanonicalJson);

        if ($document->documentJcsSha256 !== null && ! hash_equals($document->documentJcsSha256, $computedDocSha256)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.document_jcs_mismatch',
                detail: sprintf(
                    'Supplied documentJcsSha256 "%s" does not match computed RFC 8785 JCS SHA-256 "%s".',
                    $document->documentJcsSha256,
                    $computedDocSha256,
                ),
            );
        }

        $signedDoc = $document->withDocumentJcsSha256($computedDocSha256);
        $payload = $signedDoc->toPayloadArray();
        $canonicalPayloadJson = $this->canonicalizeStrictNoDuplicates($payload);
        $payloadJcsDigest = JcsDigest::ofCanonical($canonicalPayloadJson)->value;

        $envelope = new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: FinanceDocumentReadyV1::EVENT_TYPE,
            schemaVersion: 1,
            occurredAt: $occurredAt,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $signedDoc->accountId,
            scopeId: $signedDoc->companyId,
            originScopeType: 'company',
            originScopeId: $signedDoc->companyId,
            actorType: 'human',
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            orderingKey: $signedDoc->sourceEntityRef->toUrn(),
            orderingSeq: $signedDoc->documentRevision,
            revision: $signedDoc->documentRevision,
            payloadSha256: $payloadJcsDigest,
            traceparent: $traceparent,
            causationId: $signedDoc->operationId,
            correlationId: $signedDoc->operationId,
            payload: $payload,
        );

        ($this->outboxWriter)($envelope);

        return $envelope;
    }

    /**
     * Parses a raw JSON finance document payload with strict RFC 8785 duplicate-key and zero-float
     * enforcement (S02) before constructing and publishing `FinanceDocumentReadyV1`.
     */
    #[\NoDiscard]
    public function publishFromRawJson(
        string $rawJson,
        DateTimeImmutable $occurredAt,
        string $actorId,
        string $activeRoleId,
        string $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    ): EventEnvelope {
        try {
            $canonical = $this->canonicalizer->canonicalize($rawJson, true);
            /** @var mixed $data */
            $data = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.duplicate_json_key',
                detail: 'Finance document JSON contains duplicate object keys (S02): '.$e->getMessage(),
                previous: $e,
            );
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_json_payload',
                detail: 'Finance document JSON is malformed or contains forbidden floats (S02): '.$e->getMessage(),
                previous: $e,
            );
        }

        if (! is_array($data)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_json_payload',
                detail: 'Finance document JSON root must be an object.',
            );
        }

        $rawLines = $data['lines'] ?? null;
        if (! is_array($rawLines) || $rawLines === [] || ! array_is_list($rawLines)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.empty_document_lines',
                detail: 'Finance document JSON must include a non-empty lines list.',
            );
        }

        $lines = [];
        foreach ($rawLines as $rawLine) {
            if (! is_array($rawLine)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'finance.invalid_line_item',
                    detail: 'Each line item in finance document JSON must be an object.',
                );
            }
            $lines[] = new FinanceDocumentLineV1(
                lineNo: (int) ($rawLine['line_no'] ?? 0),
                itemCode: (string) ($rawLine['item_code'] ?? ''),
                description: (string) ($rawLine['description'] ?? ''),
                okeiUnitCode: (string) ($rawLine['okei_unit_code'] ?? ''),
                quantityFixed6: (string) ($rawLine['quantity_fixed6'] ?? ''),
                unitPriceNetMinor: (int) ($rawLine['unit_price_net_minor'] ?? 0),
                netMinor: (int) ($rawLine['net_minor'] ?? 0),
                vatRateCode: VatRateCode::from((string) ($rawLine['vat_rate_code'] ?? '')),
                vatMinor: (int) ($rawLine['vat_minor'] ?? 0),
                grossMinor: (int) ($rawLine['gross_minor'] ?? 0),
                costCenterCode: isset($rawLine['cost_center_code']) && is_string($rawLine['cost_center_code']) ? $rawLine['cost_center_code'] : null,
                analyticProjectRef: isset($rawLine['analytic_project_ref']) && is_string($rawLine['analytic_project_ref']) ? $rawLine['analytic_project_ref'] : null,
            );
        }

        $sourceRef = $this->parseEntityRef((string) ($data['source_entity_ref'] ?? ''));
        $counterpartyRef = $this->parseEntityRef((string) ($data['counterparty_entity_ref'] ?? ''));
        $supersedesRef = isset($data['supersedes_entity_ref']) && is_string($data['supersedes_entity_ref']) && $data['supersedes_entity_ref'] !== ''
            ? $this->parseEntityRef($data['supersedes_entity_ref'])
            : null;

        $relatedRefs = [];
        if (is_array($data['related_entity_refs'] ?? null)) {
            foreach ($data['related_entity_refs'] as $relRaw) {
                if (is_string($relRaw) && $relRaw !== '') {
                    $relatedRefs[] = $this->parseEntityRef($relRaw);
                }
            }
        }

        $document = new FinanceDocumentReadyV1(
            operationId: (string) ($data['operation_id'] ?? ''),
            idempotencyKey: (string) ($data['idempotency_key'] ?? ''),
            accountId: (string) ($data['account_id'] ?? ''),
            companyId: (string) ($data['emitter_scope_id'] ?? ''),
            sourceModuleSlug: (string) ($data['source_module_slug'] ?? ''),
            sourceEntityRef: $sourceRef,
            documentRevision: (int) ($data['document_revision'] ?? 0),
            supersedesEntityRef: $supersedesRef,
            documentKind: FinanceDocumentKind::from((string) ($data['document_kind'] ?? '')),
            documentNumber: (string) ($data['document_number'] ?? ''),
            documentDate: new DateTimeImmutable((string) ($data['document_date'] ?? 'now')),
            accountingDirection: (string) ($data['accounting_direction'] ?? ''),
            counterpartyCompanyRef: $counterpartyRef,
            counterpartyInn: (string) ($data['counterparty_inn'] ?? ''),
            counterpartyKpp: isset($data['counterparty_kpp']) && is_string($data['counterparty_kpp']) ? $data['counterparty_kpp'] : null,
            currency: (string) ($data['currency'] ?? ''),
            totalNetMinor: (int) ($data['total_net_minor'] ?? 0),
            totalVatMinor: (int) ($data['total_vat_minor'] ?? 0),
            totalGrossMinor: (int) ($data['total_gross_minor'] ?? 0),
            lines: $lines,
            relatedEntityRefs: $relatedRefs,
            signedXmlVaultFileRef: isset($data['signed_xml_file_ref']) && is_string($data['signed_xml_file_ref']) ? $data['signed_xml_file_ref'] : null,
            documentJcsSha256: isset($data['document_jcs_sha256']) && is_string($data['document_jcs_sha256']) ? $data['document_jcs_sha256'] : null,
        );

        return $this->publish($document, $occurredAt, $actorId, $activeRoleId, $traceparent);
    }

    /**
     * @param array<string, mixed> $value
     */
    private function canonicalizeStrictNoDuplicates(array $value): string
    {
        try {
            return $this->canonicalizer->canonicalizeValue($value, true);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_canonical_json',
                detail: 'Failed RFC 8785 JCS canonicalization: '.$e->getMessage(),
                previous: $e,
            );
        }
    }

    private function parseEntityRef(string $raw): EntityRef
    {
        $stripped = str_starts_with($raw, 'urn:flex:entity:')
            ? substr($raw, strlen('urn:flex:entity:'))
            : $raw;
        $parts = explode(':', $stripped, 2);
        if (count($parts) !== 2) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_entity_ref',
                detail: sprintf('Malformed EntityRef "%s".', $raw),
            );
        }

        return EntityRef::of($parts[0], $parts[1]);
    }
}
