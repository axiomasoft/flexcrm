<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;

/**
 * Fenced outbox consumer (`S06`) handling `core.finance.document_ready.v1` (`S04`:467):
 * automatically places a `402fz_accounting_primary` LegalHold for `>= 5` years
 * (`10` years for pledge/collateral contracts per 402-FZ Art. 29 & Rosarkhiv Order No. 236).
 */
final readonly class StatutoryLegalHoldAutoPlaceConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.statutory_legal_hold_auto_place';
    private const string SYSTEM_ACTOR_UUID = '00000000-0000-7000-8000-000000000001';

    /** @var list<string> */
    private const array TEN_YEAR_PLEDGE_KINDS = [
        'pledge_contract',
        'collateral_contract',
        'mortgage_contract',
        'договор залога',
        'договор_залога',
    ];

    public function __construct(private LegalHoldRepository $holds) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'core.finance.document_ready')) {
            return;
        }

        $payload = $envelope->payload;
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        $documentKind = trim((string) ($payload['document_kind'] ?? ''));

        [$scopeType, $scopeId] = $this->resolveTargetScope($payload, $envelope->originScopeId);
        if ($companyId === '' || $scopeId === '' || $documentKind === '') {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: 'core.finance.document_ready.v1 requires company_id, document_kind, and source target ID.',
            );
        }

        $retentionYears = self::resolveRetentionYears($documentKind);
        $taxDateRaw = isset($payload['tax_date']) ? (string) $payload['tax_date'] : null;
        $baseDate = $taxDateRaw !== null && $taxDateRaw !== ''
            ? new DateTimeImmutable($taxDateRaw, new DateTimeZone('UTC'))
            : $envelope->occurredAt->setTimezone(new DateTimeZone('UTC'));

        // Statutory retention starts after the end of the reporting calendar year (402-FZ Art. 29)
        $endOfTaxYear = new DateTimeImmutable(sprintf('%d-12-31T23:59:59+00:00', (int) $baseDate->format('Y')));
        $retainUntil = $endOfTaxYear->modify(sprintf('+%d years', $retentionYears));

        $actorId = $envelope->actorId ?? self::SYSTEM_ACTOR_UUID;
        $reason = sprintf(
            'Automatic 402-FZ Art. 29 / Rosarkhiv Order #236 statutory hold (%dy) for primary document "%s".',
            $retentionYears,
            $documentKind,
        );

        $externalRef = isset($payload['source_entity_ref']) && is_string($payload['source_entity_ref'])
            ? $payload['source_entity_ref']
            : $documentKind.':'.$scopeId;

        $_ = $this->holds->placeHold(
            accountId: $envelope->accountId,
            companyId: $companyId,
            scopeType: $scopeType,
            scopeId: strtolower($scopeId),
            holdCategory: '402fz_accounting_primary',
            legalBasisCode: 'fz402_art29_rosarkhiv_236',
            reason: $reason,
            placedByUserId: $actorId,
            retainUntil: $retainUntil,
            externalRef: $externalRef,
            idempotencyKey: 'auto402fz:'.$envelope->eventId,
            now: $envelope->occurredAt->setTimezone(new DateTimeZone('UTC')),
            activeRoleId: $envelope->activeRoleId,
            traceparent: $envelope->traceparent,
        );
    }

    public static function resolveRetentionYears(string $documentKind): int
    {
        $trimmed = trim($documentKind);
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
        if (in_array($normalized, self::TEN_YEAR_PLEDGE_KINDS, true)
            || str_contains($normalized, 'pledge')
            || str_contains($normalized, 'залог')
            || str_contains($normalized, 'ЗАЛОГ')
            || str_contains($normalized, 'Залог')) {
            return 10;
        }

        return 5;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}
     */
    private function resolveTargetScope(array $payload, string $fallbackOriginId): array
    {
        if (isset($payload['node_id']) && is_string($payload['node_id']) && $payload['node_id'] !== '') {
            return ['node', $payload['node_id']];
        }

        if (isset($payload['drive_id']) && is_string($payload['drive_id']) && $payload['drive_id'] !== '') {
            return ['entity_drive', $payload['drive_id']];
        }

        $ref = $payload['source_entity_ref'] ?? null;
        if (is_array($ref) && isset($ref['entity_id'])) {
            return ['entity_drive', (string) $ref['entity_id']];
        }
        if (is_string($ref) && $ref !== '') {
            $parts = explode(':', $ref);
            $candidate = end($parts);
            if (is_string($candidate) && $candidate !== '') {
                return ['entity_drive', $candidate];
            }
        }

        return ['entity_drive', (string) ($payload['entity_id'] ?? $fallbackOriginId)];
    }
}
