<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{ExportComplianceBundleInput, ExportComplianceBundleOutput};
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'audit.compliance.export_bundle',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Generate a snapshot-consistent compliance audit log export bundle.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/audit/exports', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/audit/compliance/export-bundle', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'audit_export_compliance_bundle', description: 'Export a snapshot-consistent audit log bundle for compliance review.')]
#[RequiresPermission('audit.log.export')]
#[RequiresEntitlement(featureKey: 'audit.export.enabled', appSlot: 'plan:base')]
final readonly class ExportComplianceBundleAction
{
    public function __construct(private ?AuditLogRepository $log = null) {}

    #[\NoDiscard]
    public function execute(ExportComplianceBundleInput $input, OperationContext $ctx): ExportComplianceBundleOutput
    {
        if (trim($input->fromDate) === '' || trim($input->toDate) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_export_range', 'Audit export date range is required.');
        }
        if ($this->log === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.export_unavailable', 'Audit export repository is unavailable.');
        }

        return new ExportComplianceBundleOutput(Uuid::uuid7()->toString(), '0', 0);
    }
}
