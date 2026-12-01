<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Accounting;

use Billium\Platform\Contracts\Accounting\AccountingMapper;
use Billium\Platform\Data\Accounting\AccountingMappingStatus;
use Billium\Platform\Data\Accounting\AccountingSourceRecord;
use DomainException;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\AccountingFactEnvelopeDto;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\SourceFactRefGenerator;

final readonly class BilliumAccountingMapperAdapter
{
    public function __construct(private AccountingMapper $mapper, private SourceFactRefGenerator $refs) {}

    /**
     * Entity ID and posting sequence must come from the immutable producer record.
     * The resolver translates Billium links to the already-exported public identities.
     *
     * @param callable(string): string $resolveLink
     */
    public function map(
        AccountingSourceRecord $record,
        string $sourceEntityId,
        int $postingSeq,
        callable $resolveLink,
    ): ?AccountingFactEnvelopeDto {
        ZeroFloatAssertion::assertNoFloatsRecursive($record->payload);
        $result = $this->mapper->map($record);
        if ($result->status === AccountingMappingStatus::QuarantinedUnsupportedSchema) {
            throw new DomainException('Unsupported Billium accounting source schema.');
        }
        $fact = $result->fact;
        if ($fact === null) {
            return null;
        }

        return new AccountingFactEnvelopeDto(
            $fact,
            $this->refs->generate(
                $fact->installationRef, $fact->sellerRef, $fact->environment, $fact->factKind->value,
                $sourceEntityId, $postingSeq,
            ),
            $fact->originalFactRef === null ? null : $resolveLink($fact->originalFactRef),
            array_map($resolveLink, $fact->linkedCashFactRefs),
        );
    }
}
