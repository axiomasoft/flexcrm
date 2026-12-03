<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Contracts;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use stdClass;

final readonly class RenderRequestDto
{
    private function __construct(
        public string $template,
        public bool $templateIsId,
        public string $drive,
        public string $folder,
        public string $format,
        public string $idempotencyKey,
        public string $snapshot,
        public string $snapshotSha256,
        public ?LegalHoldPolicyDto $legalHoldPolicy,
        public ?string $sourceType,
        public ?string $sourceId,
        public string $fingerprint,
    ) {}

    public static function fromObject(stdClass $input, JcsCanonicalizer $jcs, ?string $templateId = null): self
    {
        $template = $templateId === null ? ($input->template_code ?? null) : self::uuid($templateId);
        $format = $input->output_format ?? null;
        $formats = $input->output_formats ?? null;
        if ($formats !== null) {
            if ($format !== null || !is_array($formats) || count($formats) !== 1) {
                throw DocumentTemplatesProblems::fromCode('invalid_render_request');
            }
            $format = $formats[0] ?? null;
        }
        $key = $input->idempotency_key ?? null;
        $sourceType = $input->source_entity_type ?? null;
        $sourceId = $input->source_entity_id ?? null;
        $policy = $input->legal_hold_policy ?? null;
        if (!is_string($template) || preg_match('/\A[a-z0-9][a-z0-9_.-]{0,95}\z/', $template) !== 1
            || !in_array($format, ['docx', 'pdf', 'pdf_a2b'], true)
            || !is_string($key) || preg_match('/\Ajcs-sha256-v1:[0-9a-f]{64}\z/', $key) !== 1
            || !($input->snapshot ?? null) instanceof stdClass
            || ($policy !== null && !$policy instanceof stdClass)
            || (($sourceId === null) !== ($sourceType === null))
            || ($sourceType !== null && (!is_string($sourceType) || preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $sourceType) !== 1))) {
            throw DocumentTemplatesProblems::fromCode('invalid_render_request');
        }
        $drive = self::uuid($input->target_drive_id ?? null);
        $folder = self::uuid($input->target_folder_node_id ?? null);
        $sourceId = $sourceId === null ? null : self::uuid($sourceId);
        $snapshot = $jcs->canonicalize(json_encode($input->snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true);
        $digest = hash('sha256', $snapshot);
        if (strlen($snapshot) > 1_048_576 || (isset($input->data_snapshot_sha256) && $input->data_snapshot_sha256 !== $digest)) {
            throw DocumentTemplatesProblems::fromCode('invalid_render_snapshot');
        }
        $hold = $policy === null ? null : LegalHoldPolicyDto::fromObject($policy);
        $fingerprint = hash('sha256', $jcs->canonicalize(json_encode([
            $template, $templateId !== null, $drive, $folder, $format, $digest, $hold?->fields(), $sourceType, $sourceId,
        ], JSON_THROW_ON_ERROR)));

        return new self($template, $templateId !== null, $drive, $folder, $format, $key, $snapshot, $digest, $hold, $sourceType, $sourceId, $fingerprint);
    }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_render_request');
        }

        return $value;
    }
}
