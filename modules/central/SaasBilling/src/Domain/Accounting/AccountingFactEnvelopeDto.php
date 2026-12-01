<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Accounting;

use Billium\Platform\Data\Accounting\AccountingFactEnvelope;
use InvalidArgumentException;

final readonly class AccountingFactEnvelopeDto
{
    public const SCHEMA_V1 = 'billium.accounting.fact.v1';

    public function __construct(
        private AccountingFactEnvelope $fact,
        public string $sourceFactRef,
        public ?string $originalFactRef,
        public array $linkedCashFactRefs,
    ) {
        if ($fact->schemaVersion !== self::SCHEMA_V1 || $fact->money->minor <= 0
            || !str_starts_with($sourceFactRef, 'fact:'.$fact->factKind->value.':')) {
            throw new InvalidArgumentException('Invalid Billium accounting fact.');
        }
        foreach (array_filter([$sourceFactRef, $originalFactRef, ...$linkedCashFactRefs], static fn ($ref) => $ref !== null) as $ref) {
            if (preg_match('/\Afact:[a-z0-9._-]+:[0-9a-f]{32}\z/', $ref) !== 1) {
                throw new InvalidArgumentException('Invalid accounting fact reference.');
            }
        }
    }

    public function nativeRef(): string
    {
        return $this->fact->sourceFactRef;
    }

    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA_V1,
            'sourceFactRef' => $this->sourceFactRef,
            'factKind' => $this->fact->factKind->value,
            'category' => $this->fact->category->value,
            'installationRef' => $this->fact->installationRef,
            'sellerRef' => $this->fact->sellerRef,
            'environment' => $this->fact->environment,
            'sourceLineage' => $this->fact->sourceLineage,
            'economicEffectRef' => $this->fact->economicEffectRef,
            'money' => ['minor' => (string) $this->fact->money->minor, 'currency' => $this->fact->money->currency->code],
            'occurredAt' => $this->fact->occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'snapshotDigest' => $this->fact->snapshotDigest,
            'originalFactRef' => $this->originalFactRef,
            'linkedCashFactRefs' => $this->linkedCashFactRefs,
            'exceptional' => $this->fact->exceptional,
        ];
    }
}
