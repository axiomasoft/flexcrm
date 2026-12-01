<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Smeta;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class OfficeFilesKsRenderAdapter
{
    public function __construct(private WireClient $wire, private JcsCanonicalizer $json) {}

    /** Derive a stable Wire ID for each independently idempotent artifact. */
    public function enqueue(WireContext $context, string $operationId, string $actId, string $form, string $format,
        array $snapshot, array $target, array $hold): string
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'files' || $context->companyId === null
            || $context->companyMode->isSystem()) {
            throw new WireError('tenant_scope_mismatch', 403, 'Invalid Files Wire context.');
        }
        $template = match ($form) {
            'ks2' => 'ks2_okud_0322005_v1',
            'ks3' => 'ks3_okud_0322006_v1',
            default => throw new InvalidArgumentException('Unknown construction form.'),
        };
        if (!in_array($format, ['pdf_a2b', 'docx'], true)) {
            throw new InvalidArgumentException('Unsupported construction render format.');
        }
        $source = $this->json->canonicalize(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
        $payload = [
            'template_code' => $format === 'docx' ? $template.'_docx' : $template,
            'output_format' => $format, 'source_entity_type' => 'cns_ks_bundle_artifact', 'source_entity_id' => $actId,
            'target_drive_id' => $target['target_drive_id'], 'target_folder_node_id' => $target['target_folder_node_id'],
            'snapshot' => $snapshot, 'data_snapshot_sha256' => hash('sha256', $source), 'legal_hold_policy' => $hold,
        ];
        $body = $this->json->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
        // Wire requires UUIDv7 operation IDs. Preserve the parent timestamp
        // and replace its random bits with a deterministic artifact namespace.
        $id = self::artifactOperation($operationId, $form.':'.$format);
        $receipt = $this->wire->call(new WireOperation('files.templates.render_from_snapshot', 'POST', '/internal/v1/files/templates/render-from-snapshot'),
            $context, $id, JcsDigest::ofCanonical($body)->value, $body);
        $job = $receipt->result->data->render_job_id ?? null;
        if ($receipt->result->outcome !== WireOutcome::Applied || $receipt->result->status !== 202
            || !is_string($job) || !Str::isUuid($job)) {
            throw new WireError('construction_render_unconfirmed', 503, 'Files render job is unconfirmed.', true);
        }
        return $job;
    }

    public static function artifactOperation(string $operationId, string $artifact): string
    {
        if (!preg_match(WireContext::UUID_V7, $operationId)) {
            throw new InvalidArgumentException('Expected a UUIDv7 render operation ID.');
        }
        $hash = str_replace('-', '', Uuid::uuid5($operationId, $artifact)->toString());
        return substr($operationId, 0, 14).'7'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20);
    }

    public static function legalHold(string $class, string $periodEnd): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodEnd);
        if ($date === false || $date->format('Y-m-d') !== $periodEnd) {
            throw new InvalidArgumentException('Expected a valid reporting period end.');
        }
        $year = (int) $date->format('Y');
        $years = match ($class) {
            'repair_5y', 'oks_permanent' => 5,
            'gph_50y' => 50,
            default => throw new InvalidArgumentException('Unknown construction retention class.'),
        };
        return [
            'required' => true, 'basis_code' => $class, 'reporting_year' => $year, 'retention_years' => $years,
            'hold_until' => $class === 'oks_permanent' ? null : sprintf('%04d-01-01T00:00:00Z', $year + $years + 1),
        ];
    }
}
