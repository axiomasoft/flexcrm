<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Commerz;

use Axiomasoft\Commerz\Contracts\CommerzException;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use Throwable;

/**
 * ACL Adapter 4/5 encapsulating `axiomasoft/commerz` order placement and billing documents.
 */
final readonly class CommerzOrderBillingAdapter implements CommerzOrderBillingGateway
{
    public function __construct(
        private ?object $commerzOrderDriver = null,
    ) {}

    public function createAndPlaceOrder(
        string $companyId,
        ?string $quoteId,
        array $lines,
        string $currency,
        string $shipmentTaxDate,
        ?string $dealId = null,
        ?string $idempotencyKey = null,
    ): array {
        try {
            if ($this->commerzOrderDriver !== null && method_exists($this->commerzOrderDriver, 'createAndPlaceOrder')) {
                $payloadLines = array_map(
                    static fn (QuoteLineItem $line): array => $line->toSnapshotArray(),
                    $lines,
                );
                /** @var array{commerz_order_ref?: string, order_number?: string, status?: string} $raw */
                $raw = $this->commerzOrderDriver->createAndPlaceOrder(
                    $companyId,
                    $quoteId,
                    $payloadLines,
                    strtoupper($currency),
                    $shipmentTaxDate,
                    $dealId,
                    $idempotencyKey,
                );

                return [
                    'commerz_order_ref' => (string) ($raw['commerz_order_ref'] ?? 'order:'.UuidV7::generate()),
                    'order_number' => (string) ($raw['order_number'] ?? ('ORD-'.substr(UuidV7::generate(), 0, 8))),
                    'status' => (string) ($raw['status'] ?? 'issued'),
                ];
            }

            $token = strtoupper(substr(str_replace('-', '', UuidV7::generate()), 0, 8));

            return [
                'commerz_order_ref' => 'order:'.UuidV7::generate(),
                'order_number' => 'ORD-'.$token,
                'status' => 'issued',
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }

    public function issueInvoiceForOrder(
        string $companyId,
        string $orderId,
        string $shipmentTaxDate,
    ): array {
        try {
            if ($this->commerzOrderDriver !== null && method_exists($this->commerzOrderDriver, 'issueInvoiceForOrder')) {
                /** @var array{commerz_invoice_ref?: string, invoice_number?: string, status?: string} $raw */
                $raw = $this->commerzOrderDriver->issueInvoiceForOrder($companyId, $orderId, $shipmentTaxDate);

                return [
                    'commerz_invoice_ref' => (string) ($raw['commerz_invoice_ref'] ?? 'inv:'.UuidV7::generate()),
                    'invoice_number' => (string) ($raw['invoice_number'] ?? ('INV-'.substr($orderId, 0, 8))),
                    'status' => (string) ($raw['status'] ?? 'issued'),
                ];
            }

            $token = strtoupper(substr(str_replace('-', '', $orderId), 0, 8));

            return [
                'commerz_invoice_ref' => 'inv:'.UuidV7::generate(),
                'invoice_number' => 'INV-'.$token,
                'status' => 'issued',
            ];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }

    public function listOrders(
        string $companyId,
        ?string $status = null,
        ?string $dealId = null,
        int $limit = 50,
        ?string $after = null,
    ): array {
        try {
            if ($this->commerzOrderDriver !== null && method_exists($this->commerzOrderDriver, 'listOrders')) {
                /** @var list<array<string, mixed>> $rows */
                $rows = $this->commerzOrderDriver->listOrders($companyId, $status, $dealId, $limit, $after);

                return array_map(
                    static fn (array $row): array => [
                        'order_id' => (string) $row['order_id'],
                        'order_number' => (string) $row['order_number'],
                        'status' => (string) $row['status'],
                        'shipment_tax_date' => (string) $row['shipment_tax_date'],
                        'currency' => strtoupper((string) ($row['currency'] ?? 'RUB')),
                        'total_net_minor' => ZeroFloatAssertion::parseMinorUnitsInt($row['total_net_minor']),
                        'total_vat_minor' => ZeroFloatAssertion::parseMinorUnitsInt($row['total_vat_minor']),
                        'total_gross_minor' => ZeroFloatAssertion::parseMinorUnitsInt($row['total_gross_minor']),
                    ],
                    $rows,
                );
            }

            return [];
        } catch (CommerzException|Throwable $error) {
            throw CommerzCatalogAdapter::mapCommerzFailure($error);
        }
    }
}
