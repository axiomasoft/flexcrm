<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Verticals\Construction\Contracts\KsActSigningPort;
use Illuminate\Support\Str;

final readonly class VaulterObjectDriveAdapter implements KsActSigningPort
{
    public function __construct(private WireClient $wire, private JcsCanonicalizer $jcs) {}

    public function ensure(WireContext $context, string $operationId, string $objectId): array
    {
        return $this->send($context, $operationId, new WireOperation(
            'files.drives.ensure_entity_drive', 'POST', '/internal/v1/files/drives/ensure-entity-drive',
        ), [
            'profile' => 'vertical_object', 'entity_type' => 'cns_object', 'entity_id' => $objectId,
            'seed_folders' => ['01_Сметы', '02_КС-2_КС-3', '03_Проектная_документация', '04_Фотофиксация'],
        ], 200);
    }

    public static function photoPath(string $workOrderId): string
    {
        if (!Str::isUuid($workOrderId)) {
            throw new \InvalidArgumentException('Expected work order ID.');
        }
        return '/04_Фотофиксация/WO-'.$workOrderId;
    }

    public function render(WireContext $context, string $operationId, string $actId, array $snapshot, array $target): string
    {
        $policy = $snapshot['header']['retention_class'];
        $year = (int) substr($snapshot['header']['period_to'], 0, 4);
        $snapshotHash = hash('sha256', $this->jcs->canonicalize(json_encode($snapshot, JSON_THROW_ON_ERROR), true));
        $receipt = $this->send($context, $operationId, new WireOperation(
            'files.templates.render_from_snapshot', 'POST', '/internal/v1/files/templates/render-from-snapshot',
        ), [
            'template_code' => $snapshot['header']['act_kind'],
            'source_entity_type' => 'cns_ks_act', 'source_entity_id' => $actId,
            'target_drive_id' => $target['target_drive_id'], 'target_folder_node_id' => $target['target_folder_node_id'],
            'snapshot' => $snapshot, 'data_snapshot_sha256' => $snapshotHash, 'output_formats' => ['pdf'],
            'legal_hold_policy' => [
                'enabled' => true, 'basis_code' => $policy, 'reporting_year' => $year,
                'retention_years' => match ($policy) { 'repair_5y' => 5, 'gph_50y' => 50, default => null },
            ],
        ], 202);
        if (!Str::isUuid($receipt['render_job_id'] ?? '')) {
            throw new WireError('construction_render_unconfirmed', 503, 'Files render job is unconfirmed.');
        }
        return $receipt['render_job_id'];
    }

    private function send(WireContext $context, string $operationId, WireOperation $operation, array $payload, int $status): array
    {
        if ($context->audienceCell !== 'files' || $context->issuerCell !== 'crm') {
            throw new WireError('tenant_scope_mismatch', 403, 'Invalid Files Wire context.');
        }
        $body = $this->jcs->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
        $receipt = $this->wire->call($operation, $context, $operationId, JcsDigest::ofCanonical($body)->value, $body);
        if ($receipt->result->outcome !== WireOutcome::Applied || $receipt->result->status !== $status) {
            throw new WireError('construction_files_unconfirmed', 503, 'Files operation is unconfirmed.');
        }
        return (array) $receipt->result->data;
    }
}
