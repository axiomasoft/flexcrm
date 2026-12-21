<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Vaulter\Documents\Content\OpaqueContent;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Contracts\SupportsCollaboration;
use Vaulter\Documents\Data\Types\DocumentFeatures;
use Vaulter\Documents\Data\Types\DocumentViewer;

final readonly class CanvasDocumentType implements DocumentType, SupportsCollaboration
{
    public const string KEY = 'flexcrm/canvas';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Canvas';
    }

    public function schemaVersion(): int
    {
        return CanvasDocumentCodec::SCHEMA_VERSION;
    }

    public function codec(): DocumentCodec
    {
        return new CanvasDocumentCodec();
    }

    public function defaultContent(): DocumentContent
    {
        return OpaqueContent::fromArray(CanvasDocumentCodec::emptyScene());
    }

    public function viewer(): DocumentViewer
    {
        return new DocumentViewer(
            key: self::KEY,
            props: ['schemaVersion' => CanvasDocumentCodec::SCHEMA_VERSION],
        );
    }

    public function features(): DocumentFeatures
    {
        return new DocumentFeatures(
            editable: true,
            previewable: true,
            thumbnailable: false,
            downloadable: true,
        );
    }

    public function collaborationStateFormat(): string
    {
        return 'yjs-update-v2';
    }

    public function collaborationProtocol(): string
    {
        return 'yjs';
    }

    public function projectFromState(string $state): ?DocumentContent
    {
        if ($state === '') {
            return null;
        }
        $decoded = json_decode($state, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->codec()->decode($decoded, self::schemaVersion());
    }
}
