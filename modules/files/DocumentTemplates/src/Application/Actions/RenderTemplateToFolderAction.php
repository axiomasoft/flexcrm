<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Wire #16* (`files.templates.render_to_folder`): renders a document template into a target folder
 * (including `ProjectDrive`) using FLS pre-redaction (`FieldRedactor`), isolated `bwrap` sandbox
 * outside DB transactions (`S04`), stream encryption (`ZeroTxStream`), and short TX revision commit.
 */
#[Operation(
    id: 'files.templates.render_to_folder',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Render a document template into a target folder inside the hardened bwrap sandbox.',
)]
#[ExposeWire(
    path: '/internal/v1/files/templates/render-to-folder',
    allowedCallers: ['crm', 'files'],
    mutation: true,
)]
#[RequiresPermission('templates.template.render')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class RenderTemplateToFolderAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array SUPPORTED_FORMATS = ['pdf_a2b', 'docx', 'pdf'];

    /**
     * @param ?Closure(string, string, array<array-key, mixed>, array<string, mixed>, int): array<string, mixed> $sandboxRenderer
     * @param ?Closure(string, string, string): array<string, mixed> $streamEncryptor
     * @param ?Closure(array<string, mixed>, OperationContext): array<string, mixed> $revisionCommitter
     * @param ?Closure(string, string, OperationContext): void $failureRecorder
     * @param ?Closure(): void $idleTxAsserter
     * @param ?Closure(string, string, string, ?string, OperationContext): array{fls_policy?: array<string, mixed>, requested_fields?: list<string>} $flsPolicyResolver
     * @param ?Closure(): int $queueDepthProvider
     */
    public function __construct(
        private FieldRedactor $redactor = new FieldRedactor(),
        private ?Closure $sandboxRenderer = null,
        private ?Closure $streamEncryptor = null,
        private ?Closure $revisionCommitter = null,
        private ?Closure $failureRecorder = null,
        private ?Closure $idleTxAsserter = null,
        private ?Closure $flsPolicyResolver = null,
        private ?Closure $queueDepthProvider = null,
    ) {}

    #[\NoDiscard]
    public function execute(RenderTemplateToFolderInput $input, OperationContext $ctx): RenderTemplateToFolderOutput
    {
        if (trim($input->templateCode) === ''
            || preg_match(self::UUID_PATTERN, $input->targetDriveId) !== 1
            || preg_match(self::UUID_PATTERN, $input->targetFolderNodeId) !== 1) {
            throw DocumentTemplatesProblems::fromCode('validation_failed', 422, 'Valid templateCode, targetDriveId, and targetFolderNodeId are required.');
        }

        if (! in_array($input->outputFormat, self::SUPPORTED_FORMATS, true)) {
            throw DocumentTemplatesProblems::fromCode('unsupported_render_format', 422, 'Output format must be pdf_a2b, docx, or pdf.');
        }

        if ($this->idleTxAsserter === null
            || $this->sandboxRenderer === null
            || $this->streamEncryptor === null
            || $this->revisionCommitter === null) {
            throw DocumentTemplatesProblems::fromCode(
                'renderer_unavailable',
                503,
                'RenderTemplateToFolderAction requires idleTxAsserter, sandboxRenderer, streamEncryptor, and revisionCommitter.',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentTemplatesProblems::fromCode('scope_required', 403);
        $entityType = $input->sourceEntityType ?? 'crm.entity';

        $flsSpec = $this->flsPolicyResolver !== null
            ? ($this->flsPolicyResolver)($ctx->accountId->value, $companyId, $entityType, $input->sourceEntityId, $ctx)
            : [];
        /** @var array<string, mixed> $flsPolicy */
        $flsPolicy = is_array($flsSpec['fls_policy'] ?? null) ? $flsSpec['fls_policy'] : [];
        /** @var list<string> $requestedFields */
        $requestedFields = is_array($flsSpec['requested_fields'] ?? null)
            ? array_values(array_filter($flsSpec['requested_fields'], is_string(...)))
            : [];

        $redactedPayload = $this->redactor->redactPayload(
            $entityType,
            $input->decodedPayload(),
            $flsPolicy,
            $requestedFields,
        );

        $renderJobId = $ctx->operationId->value;
        $queueDepth = $this->queueDepthProvider !== null ? ($this->queueDepthProvider)() : 0;

        try {
            ($this->idleTxAsserter)();

            $rendered = ($this->sandboxRenderer)(
                $input->templateCode,
                $input->outputFormat,
                $redactedPayload,
                $flsPolicy,
                $queueDepth,
            );

            if (($rendered['status'] ?? null) === 'queued_async' || ($rendered['http_status'] ?? 200) === 202) {
                return new RenderTemplateToFolderOutput(
                    renderJobId: $renderJobId,
                    status: 'queued_async',
                    httpStatus: 202,
                    outputFormat: $input->outputFormat,
                    targetDriveId: strtolower($input->targetDriveId),
                    targetFolderNodeId: strtolower($input->targetFolderNodeId),
                    vaulterRef: null,
                    sha256: null,
                    byteSize: 0,
                    outboxEvents: [],
                );
            }

            if (! is_string($rendered['bytes'] ?? null) || $rendered['bytes'] === '') {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503, 'RendererSandbox returned empty output.');
            }
            $rawBytes = $rendered['bytes'];

            ($this->idleTxAsserter)();

            $encrypted = ($this->streamEncryptor)($rawBytes, $ctx->accountId->value.':'.$companyId.':'.$renderJobId, $input->outputFormat);
            if (($encrypted['scan_status'] ?? 'pending') !== 'clean') {
                throw DocumentTemplatesProblems::fromCode('blob_not_clean', 422, 'Encrypted render artifact did not pass malware scan.');
            }

            $sha256 = (string) ($encrypted['sha256_plain'] ?? hash('sha256', $rawBytes));
            $byteSize = max(1, (int) ($encrypted['byte_size'] ?? strlen($rawBytes)));
            $blobId = (string) ($encrypted['blob_id'] ?? $renderJobId);

            $commitResult = ($this->revisionCommitter)([
                'account_id' => $ctx->accountId->value,
                'company_id' => $companyId,
                'render_job_id' => $renderJobId,
                'target_drive_id' => strtolower($input->targetDriveId),
                'target_folder_node_id' => strtolower($input->targetFolderNodeId),
                'blob_id' => $blobId,
                'sha256' => $sha256,
                'byte_size' => $byteSize,
                'output_format' => $input->outputFormat,
                'file_name' => $input->templateCode.'.'.($input->outputFormat === 'docx' ? 'docx' : 'pdf'),
            ], $ctx);
            $vaulterRef = (string) ($commitResult['vaulter_ref'] ?? '');
            if ($vaulterRef === '') {
                throw DocumentTemplatesProblems::fromCode('commit_failed', 503, 'Revision committer did not return vaulter_ref.');
            }

            return new RenderTemplateToFolderOutput(
                renderJobId: $renderJobId,
                status: 'completed',
                httpStatus: 200,
                outputFormat: $input->outputFormat,
                targetDriveId: strtolower($input->targetDriveId),
                targetFolderNodeId: strtolower($input->targetFolderNodeId),
                vaulterRef: $vaulterRef,
                sha256: $sha256,
                byteSize: $byteSize,
                outboxEvents: ['files.render.completed.v1', 'files.revision.committed.v1'],
            );
        } catch (DomainProblem $e) {
            if ($this->failureRecorder !== null) {
                ($this->failureRecorder)($renderJobId, $e->errorCode, $ctx);
            }
            throw $e;
        }
    }
}

final readonly class RenderTemplateToFolderInput
{
    public function __construct(
        public string $templateCode,
        public string $targetDriveId,
        public string $targetFolderNodeId,
        public string $outputFormat = 'pdf_a2b',
        public string $payloadJson = '{}',
        public ?string $sourceEntityType = null,
        public ?string $sourceEntityId = null,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public static function withArrayPayload(
        string $templateCode,
        string $targetDriveId,
        string $targetFolderNodeId,
        string $outputFormat = 'pdf_a2b',
        array $payload = [],
        ?string $sourceEntityType = null,
        ?string $sourceEntityId = null,
    ): self {
        return new self(
            templateCode: $templateCode,
            targetDriveId: $targetDriveId,
            targetFolderNodeId: $targetFolderNodeId,
            outputFormat: $outputFormat,
            payloadJson: json_encode($payload === [] ? new \stdClass() : $payload, JSON_THROW_ON_ERROR),
            sourceEntityType: $sourceEntityType,
            sourceEntityId: $sourceEntityId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedPayload(): array
    {
        $decoded = json_decode($this->payloadJson, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}

final readonly class RenderTemplateToFolderOutput
{
    /**
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $renderJobId,
        public string $status,
        public int $httpStatus,
        public string $outputFormat,
        public string $targetDriveId,
        public string $targetFolderNodeId,
        public ?string $vaulterRef,
        public ?string $sha256,
        public int $byteSize,
        public array $outboxEvents,
    ) {}
}
