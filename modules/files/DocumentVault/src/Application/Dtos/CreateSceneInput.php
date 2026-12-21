<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class CreateSceneInput
{
    public string $name;
    public ?string $templateId;

    public function __construct(
        public string $driveId,
        string $name,
        public ?string $parentId = null,
        ?string $templateId = null,
        public int $schemaVersion = CanvasDocumentCodec::SCHEMA_VERSION,
    ) {
        if (!ReadDrivePageInput::uuid($driveId)) {
            throw new UnprocessableEntityHttpException('Invalid driveId.');
        }
        if ($parentId !== null && !ReadDrivePageInput::uuid($parentId)) {
            throw new UnprocessableEntityHttpException('Invalid parentId.');
        }
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 255 || str_contains($trimmed, '/') || str_contains($trimmed, '\\')) {
            throw new UnprocessableEntityHttpException('Invalid scene name.');
        }
        if ($schemaVersion !== CanvasDocumentCodec::SCHEMA_VERSION) {
            throw new UnprocessableEntityHttpException('Unsupported canvas schemaVersion.');
        }
        if ($templateId !== null && !in_array($templateId, CanvasDocumentCodec::SUPPORTED_TEMPLATES, true)) {
            throw new UnprocessableEntityHttpException('Unsupported canvas templateId.');
        }

        $this->name = $trimmed;
        $this->templateId = $templateId;
    }
}
