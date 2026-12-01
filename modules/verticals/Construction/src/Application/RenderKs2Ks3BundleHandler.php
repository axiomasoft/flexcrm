<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Verticals\Construction\Domain\Smeta\FnsXml691Generator;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\OfficeFilesKsRenderAdapter;
use Illuminate\Support\Str;

final readonly class RenderKs2Ks3BundleHandler
{
    public function __construct(private OfficeFilesKsRenderAdapter $files, private FnsXml691Generator $xml) {}

    /**
     * Dispatch a persisted act snapshot outside the CRM transaction. Files must
     * save XML and its hold atomically. PDF and DOCX are queued independently.
     */
    public function dispatch(WireContext $context, string $operationId, string $actId, array $snapshot,
        array $target, array $fnsDocument, string $fnsSchema, Closure $archiveHeldXml): array
    {
        $hold = OfficeFilesKsRenderAdapter::legalHold($snapshot['header']['retention_class'], $snapshot['header']['period_to']);
        $xml = $this->xml->generate($fnsDocument, $fnsSchema);
        $jobs = [];
        foreach (['ks2', 'ks3'] as $form) {
            foreach (['pdf_a2b', 'docx'] as $format) {
                $jobs[$form][$format] = $this->files->enqueue($context, $operationId, $actId, $form, $format, $snapshot, $target, $hold);
            }
        }
        $receipt = $archiveHeldXml($context, OfficeFilesKsRenderAdapter::artifactOperation($operationId, 'fns_691_xml'),
            $target, $xml, $hold);
        if (!is_string($receipt['vaulter_ref'] ?? null) || !str_starts_with($receipt['vaulter_ref'], 'vaulter:')
            || !is_string($receipt['legal_hold_id'] ?? null) || !Str::isUuid($receipt['legal_hold_id'])) {
            throw new WireError('construction_archive_unconfirmed', 503, 'The held FNS artifact could not be confirmed.', true);
        }
        return ['render_jobs' => $jobs, 'xml' => ['vaulter_ref' => $receipt['vaulter_ref'], 'legal_hold_id' => $receipt['legal_hold_id']]];
    }
}
