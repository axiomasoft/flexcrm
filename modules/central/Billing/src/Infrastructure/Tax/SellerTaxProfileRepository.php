<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Tax;

use Billium\Laravel\CommercialClient;
use DateTimeImmutable;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Contracts\RlsContextScope;
use FlexCrm\Modules\Billing\Domain\Tax\TaxMode;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshot;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshotKind;
use Illuminate\Database\Connection;
use RuntimeException;
use stdClass;

final readonly class SellerTaxProfileRepository
{
    public function __construct(
        private RlsContextScope $rls,
        private BillingScopeContext $scopes,
        private ?CommercialClient $commercial = null,
    ) {}

    public function at(string $sellerRef, string $environment, DateTimeImmutable $taxPoint): stdClass
    {
        $scope = $this->scopes->current();

        return $this->rls->read($scope->installationRef, $sellerRef, $environment, null,
            static fn (Connection $db): stdClass => $db->selectOne(<<<'SQL'
                SELECT id, inn, kpp, ogrn_or_ogrnip, ogrnip_issued_date, tax_system, vat_regime,
                    software_registry_exempt, special_vat_start_quarter, fiscalize_b2b_sbp, lower(valid_period) AS valid_from
                FROM billing.cp_tax_seller_profiles
                WHERE seller_ref = ? AND environment = ? AND valid_period @> CAST(? AS timestamptz)
                SQL, [$sellerRef, $environment, $taxPoint->format('Y-m-d H:i:s.uP')])
                ?? throw new RuntimeException('No versioned seller tax profile covers the tax point.'));
    }

    public function originalRatingSnapshot(string $sellerRef, string $environment, string $occurrence, string $ref): TaxSnapshot
    {
        $scope = $this->scopes->current();
        if ($this->commercial === null || $scope->sellerRef !== $sellerRef || $scope->environment !== $environment) {
            throw new RuntimeException('Original rating tax evidence requires a scoped CommercialClient.');
        }

        $result = $this->commercial->readOccurrence($occurrence)->object('result');
        $ratedBasisRef = $result->optionalString('ratedBasisRef') ?? '';
        if ($ratedBasisRef === '') {
            throw new RuntimeException('Original rating tax evidence is unavailable.');
        }
        $replay = json_decode(json_encode($this->commercial->replayRating($ratedBasisRef)->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $taxes = $replay['result']['basis']['components'] ?? [];
        foreach ($taxes as $component) {
            $tax = $component['input']['tax'] ?? null;
            if (is_array($tax) && ($tax['snapshotRef'] ?? null) === $ref) {
                return new TaxSnapshot(
                    (string) $tax['snapshotRef'],
                    TaxSnapshotKind::from((string) ($tax['kind'] ?? 'standard')),
                    TaxMode::from((string) $tax['mode']),
                    (string) $tax['jurisdiction'],
                    (string) $tax['taxCode'],
                    (string) $tax['rate'],
                    new DateTimeImmutable((string) $tax['effectiveDate']),
                    new DateTimeImmutable((string) $tax['taxPoint']),
                    isset($tax['noTaxReason']) ? (string) $tax['noTaxReason'] : null,
                    (string) $tax['resolver'],
                    (string) $tax['resolverVersion'],
                    (string) $tax['inputDigest'],
                    (string) $tax['evidenceDigest'],
                );
            }
        }

        throw new RuntimeException('Original rating tax evidence is unavailable.');
    }
}
