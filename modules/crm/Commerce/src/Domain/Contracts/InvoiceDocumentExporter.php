<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;

/**
 * External Typst PDF export boundary to `apps/files` (must run strictly outside open PG TX per S04).
 */
interface InvoiceDocumentExporter
{
    /**
     * @return array{
     *     file_node_id: string,
     *     sha256: string,
     *     mime_type: string,
     * }
     */
    public function exportInvoicePdf(
        CommercialInvoice $invoice,
        CommercialOrder $order,
        ?string $correlationId = null,
    ): array;
}
