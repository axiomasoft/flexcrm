<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Tax;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Rating\Data\Tax\TaxSnapshot;
use Billium\Rating\Enums\TaxMode;
use Billium\Rating\Enums\TaxSnapshotKind;
use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use Illuminate\Database\Connection;
use RuntimeException;
use stdClass;

final readonly class SellerTaxProfileRepository
{
    public function __construct(private RlsContextScopePort $rls, private CallerContext $callers) {}

    public function at(string $sellerRef, string $environment, DateTimeImmutable $taxPoint): stdClass
    {
        $caller = $this->callers->current();

        return $this->rls->read($caller->installationRef, $sellerRef, $environment, null,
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
        $caller = $this->callers->current();
        $row = $this->rls->read($caller->installationRef, $sellerRef, $environment, null,
            static fn (Connection $db): ?stdClass => $db->selectOne(<<<'SQL'
                SELECT tax.entry->'snapshot' AS snapshot
                FROM billing.billium_rating_rated_basis AS basis
                JOIN billing.billium_rating_run AS run
                    ON (run.seller_ref, run.environment, run.id) = (basis.seller_ref, basis.environment, basis.run_id)
                CROSS JOIN LATERAL jsonb_array_elements(run.frozen_inputs->'taxes') AS tax(entry)
                WHERE basis.seller_ref = ? AND basis.environment = ? AND basis.occurrence_ref = ?
                    AND basis.kind = 'original' AND tax.entry->'snapshot'->>'snapshotRef' = ?
                LIMIT 1
                SQL, [$sellerRef, $environment, $occurrence, $ref]));
        if ($row === null) {
            throw new RuntimeException('Original rating tax evidence is unavailable.');
        }

        $tax = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return new TaxSnapshot($tax['snapshotRef'], TaxSnapshotKind::from($tax['kind']), TaxMode::from($tax['mode']),
            $tax['jurisdiction'], $tax['taxCode'], $tax['rate'], new DateTimeImmutable($tax['effectiveDate']),
            new DateTimeImmutable($tax['taxPoint']), $tax['noTaxReason'], $tax['resolver'], $tax['resolverVersion'],
            $tax['inputDigest'], $tax['evidenceDigest']);
    }
}
