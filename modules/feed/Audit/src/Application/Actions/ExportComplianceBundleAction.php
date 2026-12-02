<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{ExportComplianceBundleInput, ExportComplianceBundleOutput};
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Support\AuditOperationScope;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Throwable;

#[Operation(
    id: 'audit.compliance.export_bundle',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Generate a snapshot-consistent compliance audit log export bundle.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/audit/exports', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/audit/compliance/export-bundle', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'audit_compliance_bundle_export', description: 'Export a snapshot-consistent audit log bundle for compliance review.')]
#[RequiresPermission('audit.log.export')]
#[RequiresEntitlement(featureKey: 'audit.export.enabled', appSlot: 'plan:base')]
final readonly class ExportComplianceBundleAction
{
    private const int PAGE_SIZE = 1000;

    public function __construct(private ?AuditLogRepository $log = null) {}

    #[\NoDiscard]
    public function execute(ExportComplianceBundleInput $input, OperationContext $ctx): ExportComplianceBundleOutput
    {
        if (trim($input->fromDate) === '' || trim($input->toDate) === '' || !in_array($input->format, ['jcs_ndjson', 'json'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_export_range', 'Audit export date range and format are required.');
        }
        try {
            $from = new DateTimeImmutable($input->fromDate);
            $to = new DateTimeImmutable($input->toDate);
        } catch (Throwable) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_export_range', 'Audit export date range is malformed.');
        }
        if ($from > $to) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_export_range', 'Audit export fromDate must not exceed toDate.');
        }
        if ($this->log === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.export_unavailable', 'Audit export repository is unavailable.');
        }

        $scope = AuditOperationScope::fromContext($ctx);
        $cursor = new AuditCursor();
        $snapshotXmin = null;
        $eventCount = 0;

        for ($pageIndex = 0; $pageIndex < 100; $pageIndex++) {
            $page = $this->log->export($scope, $cursor, self::PAGE_SIZE, $snapshotXmin);
            $snapshotXmin ??= (string) ($page['snapshot_xmin'] ?? '0');
            $events = $page['events'] ?? [];
            foreach ($events as $row) {
                $createdAt = isset($row['created_at']) ? new DateTimeImmutable((string) $row['created_at']) : null;
                if ($createdAt !== null && $createdAt >= $from && $createdAt <= $to) {
                    ++$eventCount;
                }
            }
            if (count($events) < self::PAGE_SIZE) {
                break;
            }
            $last = $events[array_key_last($events)];
            $cursor = AuditCursor::after($last);
        }

        return new ExportComplianceBundleOutput($ctx->operationId->value, $snapshotXmin ?? '0', $eventCount);
    }
}
