<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `templates_render_template_from_entity` (`[HITL]`): renders a document template
 * from a CRM/vertical entity into `EntityDrive` as `pdf_a2b` or `docx` inside the `bwrap` sandbox
 * after FLS pre-redaction (`FieldRedactor`), ZeroTx encryption, and short TX revision commit.
 *
 * `maxOutputTokens: 1024` — output DTO strictly returns compact metadata without raw binary payloads.
 */
#[Operation(
    id: 'templates.templates.render_from_entity',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Render a document template from an entity into EntityDrive in pdf_a2b or docx format.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/templates/{templateId}/render', successStatus: 202)]
#[ExposeWire(
    path: '/internal/v1/templates/templates/render-from-entity',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'templates_render_template_from_entity',
    description: 'Render a document template from a CRM entity into EntityDrive as pdf_a2b or docx after confirmation.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission('templates.template.render')]
#[RequiresEntitlement(featureKey: 'templates.pdf.enabled', appSlot: 'plan:base')]
final readonly class RenderTemplateFromEntityAction
{
    public const int MAX_OUTPUT_TOKENS = 1024;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array SUPPORTED_FORMATS = ['pdf_a2b', 'docx'];

    /**
     * @param ?Closure(string, string, string, string, OperationContext): array<string, mixed> $entityDataLoader
     * @param ?Closure(string, string, array<array-key, mixed>, array<string, mixed>, int): array<string, mixed> $sandboxRenderer
     * @param ?Closure(string, string, string): array<string, mixed> $streamEncryptor
     * @param ?Closure(array<string, mixed>, OperationContext): array<string, mixed> $entityDriveCommitter
     * @param ?Closure(): void $idleTxAsserter
     * @param ?Closure(): int $queueDepthProvider
     */
    public function __construct(
        private FieldRedactor $redactor = new FieldRedactor(),
        private ?Closure $entityDataLoader = null,
        private ?Closure $sandboxRenderer = null,
        private ?Closure $streamEncryptor = null,
        private ?Closure $entityDriveCommitter = null,
        private ?Closure $idleTxAsserter = null,
        private ?Closure $queueDepthProvider = null,
    ) {}

    #[\NoDiscard]
    public function execute(RenderTemplateFromEntityInput $input, OperationContext $ctx): RenderTemplateFromEntityOutput
    {
        if (trim($input->templateId) === ''
            || trim($input->entityType) === ''
            || preg_match(self::UUID_PATTERN, $input->entityId) !== 1) {
            throw DocumentTemplatesProblems::fromCode('validation_failed', 422, 'Valid templateId, entityType, and entityId UUID are required.');
        }

        if (! in_array($input->outputFormat, self::SUPPORTED_FORMATS, true)) {
            throw DocumentTemplatesProblems::fromCode('unsupported_render_format', 422, 'Format must be pdf_a2b or docx.');
        }

        if ($ctx->channel === 'mcp'
            && ($ctx->idempotencyKey === null || preg_match('/\Aat1:[A-Za-z0-9_.-]{4,124}\z/', $ctx->idempotencyKey) !== 1)) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'templates.confirmation_required',
                detail: 'Human confirmation (ConfirmationGate at1: token) is required for templates_render_template_from_entity.',
                httpStatusOverride: 428,
            );
        }

        if ($this->idleTxAsserter === null
            || $this->entityDataLoader === null
            || $this->sandboxRenderer === null
            || $this->streamEncryptor === null
            || $this->entityDriveCommitter === null) {
            throw DocumentTemplatesProblems::fromCode(
                'renderer_unavailable',
                503,
                'RenderTemplateFromEntityAction requires idleTxAsserter, entityDataLoader, sandboxRenderer, streamEncryptor, and entityDriveCommitter.',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentTemplatesProblems::fromCode('scope_required', 403);
        $accountId = $ctx->accountId->value;

        $loaded = ($this->entityDataLoader)($accountId, $companyId, $input->entityType, strtolower($input->entityId), $ctx);

        /** @var array<array-key, mixed> $rawPayload */
        $rawPayload = is_array($loaded['payload'] ?? null) ? $loaded['payload'] : $input->decodedPayload();
        /** @var array<string, mixed> $flsPolicy */
        $flsPolicy = [];
        if (is_array($loaded['fls_policy'] ?? null)) {
            foreach ($loaded['fls_policy'] as $k => $v) {
                $flsPolicy[(string) $k] = $v;
            }
        }
        /** @var list<string> $requestedFields */
        $requestedFields = is_array($loaded['requested_fields'] ?? null)
            ? array_values(array_filter($loaded['requested_fields'], is_string(...)))
            : [];

        $redactedPayload = $this->redactor->redactPayload(
            $input->entityType,
            $rawPayload,
            $flsPolicy,
            $requestedFields,
        );

        $renderJobId = $ctx->operationId->value;
        $queueDepth = $this->queueDepthProvider !== null ? ($this->queueDepthProvider)() : 0;

        ($this->idleTxAsserter)();

        $rendered = ($this->sandboxRenderer)(
            $input->templateId,
            $input->outputFormat,
            $redactedPayload,
            $flsPolicy,
            $queueDepth,
        );

        if (($rendered['status'] ?? null) === 'queued_async' || ($rendered['http_status'] ?? 200) === 202) {
            return new RenderTemplateFromEntityOutput(
                renderJobId: $renderJobId,
                status: 'queued_async',
                httpStatus: 202,
                outputFormat: $input->outputFormat,
                vaulterRef: null,
                nodeId: null,
                revisionId: null,
                sha256: null,
                byteSize: 0,
                maxOutputTokens: self::MAX_OUTPUT_TOKENS,
                outboxEvents: [],
            );
        }

        if (! is_string($rendered['bytes'] ?? null) || $rendered['bytes'] === '') {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503, 'RendererSandbox returned empty output.');
        }
        $rawBytes = $rendered['bytes'];

        ($this->idleTxAsserter)();

        $encrypted = ($this->streamEncryptor)($rawBytes, $accountId.':'.$companyId.':'.$renderJobId, $input->outputFormat);
        if (($encrypted['scan_status'] ?? 'pending') !== 'clean') {
            throw DocumentTemplatesProblems::fromCode('blob_not_clean', 422, 'Encrypted render artifact did not pass malware scan.');
        }

        $sha256 = (string) ($encrypted['sha256_plain'] ?? hash('sha256', $rawBytes));
        $byteSize = max(1, (int) ($encrypted['byte_size'] ?? strlen($rawBytes)));
        $blobId = (string) ($encrypted['blob_id'] ?? $renderJobId);

        $committed = ($this->entityDriveCommitter)([
            'account_id' => $accountId,
            'company_id' => $companyId,
            'render_job_id' => $renderJobId,
            'template_id' => $input->templateId,
            'entity_type' => $input->entityType,
            'entity_id' => strtolower($input->entityId),
            'output_format' => $input->outputFormat,
            'blob_id' => $blobId,
            'sha256' => $sha256,
            'byte_size' => $byteSize,
        ], $ctx);
        $vaulterRef = (string) ($committed['vaulter_ref'] ?? '');
        if ($vaulterRef === '') {
            throw DocumentTemplatesProblems::fromCode('commit_failed', 503, 'EntityDrive committer did not return vaulter_ref.');
        }

        return new RenderTemplateFromEntityOutput(
            renderJobId: $renderJobId,
            status: 'completed',
            httpStatus: 200,
            outputFormat: $input->outputFormat,
            vaulterRef: $vaulterRef,
            nodeId: (string) ($committed['node_id'] ?? strtolower($input->entityId)),
            revisionId: (string) ($committed['revision_id'] ?? $renderJobId),
            sha256: $sha256,
            byteSize: $byteSize,
            maxOutputTokens: self::MAX_OUTPUT_TOKENS,
            outboxEvents: ['files.render.completed.v1', 'files.revision.committed.v1'],
        );
    }
}

final readonly class RenderTemplateFromEntityInput
{
    public function __construct(
        public string $templateId,
        public string $entityType,
        public string $entityId,
        public string $outputFormat = 'pdf_a2b',
        public string $payloadJson = '{}',
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public static function withArrayPayload(
        string $templateId,
        string $entityType,
        string $entityId,
        string $outputFormat = 'pdf_a2b',
        array $payload = [],
    ): self {
        return new self(
            templateId: $templateId,
            entityType: $entityType,
            entityId: $entityId,
            outputFormat: $outputFormat,
            payloadJson: json_encode($payload === [] ? new \stdClass() : $payload, JSON_THROW_ON_ERROR),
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

final readonly class RenderTemplateFromEntityOutput
{
    /**
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $renderJobId,
        public string $status,
        public int $httpStatus,
        public string $outputFormat,
        public ?string $vaulterRef,
        public ?string $nodeId,
        public ?string $revisionId,
        public ?string $sha256,
        public int $byteSize,
        public int $maxOutputTokens,
        public array $outboxEvents,
    ) {}
}
