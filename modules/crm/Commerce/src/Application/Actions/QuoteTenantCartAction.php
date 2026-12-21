<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\QuoteReceiptCodec;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

/**
 * Server-authoritative public cart quoting (`commerce.public.cart_quote`).
 *
 * - Supports up to 50 lines, quantities, coupons, payerType, deliveryOption, region,
 *   and delivery destination (destinationRef / deliveryAddress / pickupPointRef).
 * - Enforces delivery methods and payment restrictions from the active release's store binding.
 * - Produces preliminary quotes (region only, no checkout token) or final quotes with
 *   authenticated `quote` token, `quoteVersion`, `expiresAt`, `destinationRef`, and F7.8 `quoteDigest`.
 * - Never reserves stock.
 */
#[Operation(id: 'commerce.public.cart_quote', transactional: false, summary: 'Calculate a server-authoritative public storefront cart quote.')]
final readonly class QuoteTenantCartAction
{
    private const int MAX_LINES = 50;
    private const int DEFAULT_TTL_SECONDS = 900;

    private QuoteReceiptCodec $codec;
    private JcsCanonicalizer $jcs;

    public function __construct(?QuoteReceiptCodec $codec = null, ?JcsCanonicalizer $jcs = null)
    {
        $this->codec = $codec ?? new QuoteReceiptCodec();
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * @param array{
     *   cartId: string,
     *   lines: list<array{productCode: string, qty: int}>,
     *   payerType: string,
     *   deliveryOption?: ?string,
     *   region?: ?string,
     *   coupon?: ?string,
     *   destinationRef?: ?string,
     *   deliveryAddress?: ?array<string, string>,
     *   pickupPointRef?: ?string,
     *   cartVersion?: int
     * } $input
     * @param array<string, array{
     *   code: string,
     *   title: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   currency: string,
     *   priceMinor: int,
     *   availableQty: int,
     *   isDigital?: bool
     * }> $catalogByCode
     * @param array<string, array{optionRef: string, kind: string, label: string, rateMinor: int, regions?: list<string>}> $deliveryCatalog
     * @param array<string, array{pickupPointRef: string, region: string, address: array<string, string>}> $pickupPoints
     * @param array<string, array{code: string, discountPercent?: int, discountMinor?: int}> $coupons
     * @return array{
     *   mode: string,
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   cartId: string,
     *   currency: string,
     *   lines: list<array{productCode: string, title: string, qty: int, availableQty: int, unitPriceMinor: int, lineTotalMinor: int, insufficientStock: bool}>,
     *   subtotalMinor: int,
     *   discountMinor: int,
     *   shippingMinor: int,
     *   taxMinor: int,
     *   totalMinor: int,
     *   deliveryOptions: list<array{optionRef: string, kind: string, label: string, rateMinor: int}>,
     *   hasStockShortage: bool,
     *   quote?: string,
     *   quoteVersion?: int,
     *   quoteDigest?: string,
     *   expiresAt?: string,
     *   destinationRef?: ?string
     * }
     */
    public function execute(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $siteId,
        string $sessionHash,
        array $input,
        array $catalogByCode,
        array $deliveryCatalog = [],
        array $pickupPoints = [],
        array $coupons = [],
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?int $nowTs = null,
    ): array {
        $lines = $input['lines'] ?? [];
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.cart_lines_invalid', 'Cart must contain between 1 and 50 lines.');
        }

        $binding = $this->resolveActiveBinding($db, $companyId, $siteId);
        $storeId = $binding['storeId'];
        $priceChannelId = $binding['priceChannelId'];
        $releaseId = $binding['releaseId'];
        $config = $binding['configuration'];

        $payerType = trim((string) ($input['payerType'] ?? ''));
        if ($payerType === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.payer_type_required', 'payerType is required.');
        }
        $allowedPayers = $config['payerTypes'] ?? null;
        if (is_array($allowedPayers) && $allowedPayers !== [] && !in_array($payerType, $allowedPayers, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.payer_type_not_allowed', 'Selected payerType is not allowed for this storefront.');
        }

        $currency = null;
        $hasPhysical = false;
        $hasStockShortage = false;
        $subtotalMinor = 0;
        $quotedLines = [];

        foreach ($lines as $line) {
            $code = (string) ($line['productCode'] ?? '');
            $qty = (int) ($line['qty'] ?? 0);
            if ($code === '' || $qty < 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'commerce.cart_line_invalid', 'Each cart line requires productCode and positive qty.');
            }
            $product = $catalogByCode[$code] ?? null;
            if ($product === null
                || strtolower($product['storeId']) !== $storeId
                || strtolower($product['priceChannelId']) !== $priceChannelId) {
                throw new DomainProblem(ProblemCategory::NotFound, 'commerce.public_product_not_found', sprintf('Product "%s" not found in active storefront.', $code));
            }

            $itemCurrency = strtoupper($product['currency']);
            if ($currency === null) {
                $currency = $itemCurrency;
            } elseif ($currency !== $itemCurrency) {
                throw new DomainProblem(ProblemCategory::Validation, 'commerce.currency_mismatch', 'All cart lines must use the same currency.');
            }

            $isDigital = (bool) ($product['isDigital'] ?? false);
            if (!$isDigital) {
                $hasPhysical = true;
            }
            $availableQty = max(0, (int) $product['availableQty']);
            $insufficient = !$isDigital && $qty > $availableQty;
            if ($insufficient) {
                $hasStockShortage = true;
            }

            $unitPrice = (int) $product['priceMinor'];
            $lineTotal = $unitPrice * $qty;
            $subtotalMinor += $lineTotal;

            $quotedLines[] = [
                'productCode' => $code,
                'title' => $product['title'],
                'qty' => $qty,
                'availableQty' => $availableQty,
                'unitPriceMinor' => $unitPrice,
                'lineTotalMinor' => $lineTotal,
                'insufficientStock' => $insufficient,
            ];
        }

        $currency ??= 'RUB';

        // Apply coupon if provided
        $discountMinor = 0;
        $couponCode = isset($input['coupon']) && is_string($input['coupon']) && trim($input['coupon']) !== ''
            ? strtoupper(trim($input['coupon']))
            : null;
        if ($couponCode !== null) {
            $coupon = $coupons[$couponCode] ?? null;
            if ($coupon === null) {
                throw new DomainProblem(ProblemCategory::Validation, 'commerce.coupon_invalid', 'Invalid or expired coupon code.');
            }
            if (isset($coupon['discountMinor'])) {
                $discountMinor = min($subtotalMinor, max(0, (int) $coupon['discountMinor']));
            } elseif (isset($coupon['discountPercent'])) {
                $discountMinor = (int) floor($subtotalMinor * max(0, min(100, (int) $coupon['discountPercent'])) / 100);
            }
        }

        // Filter delivery options by store binding restrictions & region
        $allowedMethods = is_array($config['deliveryMethods'] ?? null) ? $config['deliveryMethods'] : null;
        $region = isset($input['region']) && is_string($input['region']) && trim($input['region']) !== '' ? trim($input['region']) : null;
        $availableDelivery = [];
        foreach ($deliveryCatalog as $opt) {
            if ($allowedMethods !== null && !in_array($opt['optionRef'], $allowedMethods, true)) {
                continue;
            }
            if ($region !== null && isset($opt['regions']) && !in_array($region, $opt['regions'], true)) {
                continue;
            }
            $availableDelivery[] = [
                'optionRef' => $opt['optionRef'],
                'kind' => $opt['kind'],
                'label' => $opt['label'],
                'rateMinor' => (int) $opt['rateMinor'],
            ];
        }

        $selectedOption = isset($input['deliveryOption']) && is_string($input['deliveryOption']) && trim($input['deliveryOption']) !== ''
            ? trim($input['deliveryOption'])
            : null;
        $hasDestRef = isset($input['destinationRef']) && is_string($input['destinationRef']) && trim($input['destinationRef']) !== '';
        $hasAddress = isset($input['deliveryAddress']) && is_array($input['deliveryAddress']) && $input['deliveryAddress'] !== [];
        $hasPickup = isset($input['pickupPointRef']) && is_string($input['pickupPointRef']) && trim($input['pickupPointRef']) !== '';
        $destInputCount = ($hasDestRef ? 1 : 0) + ($hasAddress ? 1 : 0) + ($hasPickup ? 1 : 0);

        $aad = QuoteReceiptCodec::buildAad($accountId, $companyId, $storeId, $sessionHash);
        $isFinal = !$hasPhysical || ($selectedOption !== null && $destInputCount === 1);

        if ($hasPhysical && $destInputCount > 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.destination_ambiguous', 'Provide exactly one of destinationRef, deliveryAddress, or pickupPointRef.');
        }

        $shippingMinor = 0;
        $resolvedDestinationRef = null;
        $destinationHash = 'digital';

        if ($hasPhysical && $selectedOption !== null) {
            $matchedOpt = null;
            foreach ($availableDelivery as $opt) {
                if ($opt['optionRef'] === $selectedOption) {
                    $matchedOpt = $opt;
                    break;
                }
            }
            if ($matchedOpt === null) {
                throw new DomainProblem(ProblemCategory::Validation, 'commerce.delivery_option_not_allowed', 'Selected delivery option is not allowed.');
            }
            $shippingMinor = $matchedOpt['rateMinor'];

            if ($isFinal) {
                if ($hasDestRef) {
                    $destClaims = $this->codec->decodeDestinationRef((string) $input['destinationRef'], $aad);
                    if (($destClaims['deliveryOption'] ?? null) !== $selectedOption) {
                        throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_destination_changed', 'destinationRef does not match selected deliveryOption.');
                    }
                    $resolvedDestinationRef = (string) $input['destinationRef'];
                    $destinationHash = (string) ($destClaims['destinationHash'] ?? '');
                } elseif ($hasPickup) {
                    $pickupRef = trim((string) $input['pickupPointRef']);
                    $point = $pickupPoints[$pickupRef] ?? null;
                    if ($point === null) {
                        throw new DomainProblem(ProblemCategory::Validation, 'commerce.pickup_point_invalid', 'Unknown pickupPointRef.');
                    }
                    $destPayload = ['kind' => 'pickup', 'pickupPointRef' => $pickupRef, 'address' => $point['address']];
                    $destinationHash = hash('sha256', $this->jcs->canonicalize(json_encode($destPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                    $resolvedDestinationRef = $this->codec->encodeDestinationRef([
                        'deliveryOption' => $selectedOption,
                        'kind' => 'pickup',
                        'pickupPointRef' => $pickupRef,
                        'destinationHash' => $destinationHash,
                    ], $aad);
                } elseif ($hasAddress) {
                    $normalizedAddress = array_map(static fn ($v): string => trim((string) $v), $input['deliveryAddress']);
                    ksort($normalizedAddress);
                    $destPayload = ['kind' => 'courier', 'address' => $normalizedAddress];
                    $destinationHash = hash('sha256', $this->jcs->canonicalize(json_encode($destPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                    $resolvedDestinationRef = $this->codec->encodeDestinationRef([
                        'deliveryOption' => $selectedOption,
                        'kind' => 'courier',
                        'address' => $normalizedAddress,
                        'destinationHash' => $destinationHash,
                    ], $aad);
                }
            }
        }

        $taxMinor = 0;
        $totalMinor = max(0, $subtotalMinor - $discountMinor) + $shippingMinor + $taxMinor;

        $response = [
            'mode' => $isFinal ? 'final' : 'preliminary',
            'siteId' => $binding['siteId'],
            'releaseId' => $releaseId,
            'storeId' => $storeId,
            'cartId' => strtolower($input['cartId']),
            'currency' => $currency,
            'lines' => $quotedLines,
            'subtotalMinor' => $subtotalMinor,
            'discountMinor' => $discountMinor,
            'shippingMinor' => $shippingMinor,
            'taxMinor' => $taxMinor,
            'totalMinor' => $totalMinor,
            'deliveryOptions' => $availableDelivery,
            'hasStockShortage' => $hasStockShortage,
        ];

        if ($isFinal) {
            $now = $nowTs ?? time();
            $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + $ttlSeconds);
            $quoteVersion = max(1, (int) ($input['cartVersion'] ?? 1));

            // F7.8 AcceptedQuoteDigest over full breakdown (not just totalMinor!)
            $breakdownForDigest = [
                'currency' => $currency,
                'deliveryOption' => $selectedOption,
                'destinationHash' => $destinationHash,
                'discountMinor' => $discountMinor,
                'lines' => array_map(static fn (array $l): array => [
                    'lineTotalMinor' => $l['lineTotalMinor'],
                    'productCode' => $l['productCode'],
                    'qty' => $l['qty'],
                    'unitPriceMinor' => $l['unitPriceMinor'],
                ], $quotedLines),
                'payerType' => $payerType,
                'shippingMinor' => $shippingMinor,
                'subtotalMinor' => $subtotalMinor,
                'taxMinor' => $taxMinor,
                'totalMinor' => $totalMinor,
            ];
            $quoteDigest = hash('sha256', $this->jcs->canonicalize(json_encode($breakdownForDigest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

            $quoteToken = $this->codec->encodeQuote([
                'accountId' => strtolower($accountId),
                'companyId' => strtolower($companyId),
                'storeId' => $storeId,
                'releaseId' => $releaseId,
                'sessionHash' => strtolower($sessionHash),
                'cartId' => strtolower($input['cartId']),
                'quoteVersion' => $quoteVersion,
                'expiresAt' => $expiresAt,
                'currency' => $currency,
                'totalMinor' => $totalMinor,
                'payerType' => $payerType,
                'deliveryOption' => $selectedOption,
                'destinationRef' => $resolvedDestinationRef,
                'destinationHash' => $destinationHash,
                'quoteDigest' => $quoteDigest,
            ], $aad);

            $response['quote'] = $quoteToken;
            $response['quoteVersion'] = $quoteVersion;
            $response['quoteDigest'] = $quoteDigest;
            $response['expiresAt'] = $expiresAt;
            $response['destinationRef'] = $resolvedDestinationRef;
        }

        return $response;
    }

    /**
     * @return array{siteId: string, releaseId: string, storeId: string, priceChannelId: string, fulfillmentRef: string, configuration: array<string, mixed>}
     */
    private function resolveActiveBinding(ConnectionInterface $db, string $companyId, string $siteId): array
    {
        $row = $db->selectOne(
            'SELECT b.site_id AS "siteId", b.release_id AS "releaseId", b.store_id AS "storeId",'
            .' b.price_channel_id AS "priceChannelId", b.fulfillment_ref AS "fulfillmentRef", b.configuration'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid AND s.active_release_id IS NOT NULL',
            [$companyId, $siteId],
        );

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.store_binding_not_found', 'No active store binding for this site.');
        }

        return [
            'siteId' => strtolower((string) $row->siteId),
            'releaseId' => strtolower((string) $row->releaseId),
            'storeId' => strtolower((string) $row->storeId),
            'priceChannelId' => strtolower((string) $row->priceChannelId),
            'fulfillmentRef' => (string) $row->fulfillmentRef,
            'configuration' => is_string($row->configuration)
                ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->configuration,
        ];
    }
}
