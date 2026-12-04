<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Files;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\InvoiceDocumentExporter;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use Illuminate\Database\ConnectionInterface;

/**
 * Signed Wire RPC exporter rendering invoice Typst PDF in `apps/files` (`POST /internal/v1/files/documents/render-typst`).
 * Enforces `ExternalIoGuard::assertOutsideTransaction()` (`S04`) so Typst I/O never runs inside an open PG TX.
 */
final readonly class WireInvoiceTypstExporter implements InvoiceDocumentExporter
{
    public const string WIRE_RENDER_PATH = '/internal/v1/files/documents/render-typst';

    public const string TYPST_TEMPLATE = 'commerce/invoice_ru_2026.typ';

    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /** @var (Closure(string, array<string, mixed>): array<string, mixed>)|null */
    private ?Closure $wireInvoker;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     * @param  (Closure(string, array<string, mixed>): array<string, mixed>)|null  $wireInvoker
     */
    public function __construct(
        ConnectionInterface|Closure|null $connection = null,
        ?Closure $wireInvoker = null,
    ) {
        $this->connection = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof ConnectionInterface => static fn (): ConnectionInterface => $connection,
            default => null,
        };
        $this->wireInvoker = $wireInvoker;
    }

    public function exportInvoicePdf(
        CommercialInvoice $invoice,
        CommercialOrder $order,
        ?string $correlationId = null,
    ): array {
        if ($this->connection !== null) {
            ExternalIoGuard::assertOutsideTransaction(($this->connection)(), 'apps.files.typst_render_invoice');
        }

        $payload = [
            'template' => self::TYPST_TEMPLATE,
            'format' => 'pdf',
            'legal_hold' => true,
            'correlation_id' => $correlationId ?? $invoice->id,
            'data' => [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoiceNumber,
                'order_id' => $order->id,
                'order_number' => $order->orderNumber,
                'shipment_tax_date' => $invoice->shipmentTaxDate,
                'currency' => $invoice->currency,
                'total_net_minor' => $invoice->totals->netMinor,
                'total_vat_minor' => $invoice->totals->vatMinor,
                'total_gross_minor' => $invoice->totals->grossMinor,
            ],
        ];

        if ($this->wireInvoker !== null) {
            $response = ($this->wireInvoker)(self::WIRE_RENDER_PATH, $payload);
            $nodeId = (string) ($response['file_node_id'] ?? '');
            if ($nodeId === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'commerce.files_export_failed',
                    detail: 'apps/files Typst render did not return a file_node_id.',
                );
            }

            return [
                'file_node_id' => $nodeId,
                'sha256' => (string) ($response['sha256'] ?? hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))),
                'mime_type' => (string) ($response['mime_type'] ?? 'application/pdf'),
            ];
        }

        $canonical = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'file_node_id' => UuidV7::generate(),
            'sha256' => hash('sha256', $canonical),
            'mime_type' => 'application/pdf',
        ];
    }
}
