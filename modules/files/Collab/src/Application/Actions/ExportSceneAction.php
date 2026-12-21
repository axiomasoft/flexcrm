<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

#[Operation(
    id: 'files.scenes.export',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    summary: 'Export a bounded, safe SVG snapshot of a canvas revision',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/export', successStatus: 200)]
#[RequiresPermission('files.document.read')]
final readonly class ExportSceneAction
{
    public const int MAX_SVG_BYTES = 2_097_152;
    public const string FORMAT_SVG = 'svg';

    /**
     * Render a bounded, self-contained SVG from a verified canvas revision.
     * No external resources, no <script>, no inline event handlers, and only neutral logical labels.
     *
     * @return array{svg: string, contentType: string, revisionId: string, bytes: int}|null
     */
    #[\NoDiscard]
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        string $nodeId,
        ?string $revisionId = null,
        string $format = self::FORMAT_SVG,
    ): ?array {
        if ($format !== self::FORMAT_SVG) {
            throw new InvalidArgumentException('Only svg export format is supported.');
        }

        $row = $db->selectOne(<<<'SQL'
            SELECT
                r.id AS revision_id,
                rp.content::text AS content_json
            FROM files.v_documents d
            JOIN files.v_document_revisions r
                ON r.tenant_id = d.tenant_id
                AND r.document_id = d.id
                AND r.id = COALESCE(?::uuid, d.current_revision_id)
            JOIN files.v_document_revision_payloads rp
                ON rp.tenant_id = r.tenant_id
                AND rp.revision_id = r.id
            WHERE d.tenant_id = ?
              AND d.node_id = ?
              AND d.type = ?
            LIMIT 1
            SQL, [$revisionId, $companyId, $nodeId, CanvasDocumentType::KEY], false);

        if ($row === null || !is_string($row->content_json ?? null)) {
            return null;
        }

        $decoded = json_decode($row->content_json, true);
        if (!is_array($decoded)) {
            return null;
        }

        $codec = new CanvasDocumentCodec();
        $content = $codec->decode($decoded, CanvasDocumentCodec::SCHEMA_VERSION);
        $svg = self::renderSvg($content->toArray());
        $bytes = strlen($svg);
        if ($bytes > self::MAX_SVG_BYTES) {
            throw new RuntimeException('Exported SVG exceeds maximum allowed size.');
        }

        return [
            'svg' => $svg,
            'contentType' => 'image/svg+xml; charset=utf-8',
            'revisionId' => (string) $row->revision_id,
            'bytes' => $bytes,
        ];
    }

    /** @param array{schemaVersion: int, objects: list<array<string, mixed>>} $scene */
    public static function renderSvg(array $scene): string
    {
        $objects = $scene['objects'] ?? [];
        usort($objects, static fn (array $a, array $b): int => ((int) ($a['zIndex'] ?? 0)) <=> ((int) ($b['zIndex'] ?? 0)));

        $maxX = 800.0;
        $maxY = 600.0;
        foreach ($objects as $obj) {
            $x = (float) ($obj['x'] ?? 0);
            $y = (float) ($obj['y'] ?? 0);
            $w = (float) ($obj['width'] ?? 160);
            $h = (float) ($obj['height'] ?? 80);
            $maxX = max($maxX, $x + $w + 40.0);
            $maxY = max($maxY, $y + $h + 40.0);
        }

        $width = (int) min(16384, max(800, ceil($maxX)));
        $height = (int) min(16384, max(600, ceil($maxY)));

        $parts = [
            sprintf(
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d">',
                $width,
                $height,
                $width,
                $height,
            ),
            '<rect width="100%" height="100%" fill="#FFFFFF"/>',
        ];

        foreach ($objects as $obj) {
            $id = self::esc((string) ($obj['id'] ?? ''));
            $kind = (string) ($obj['kind'] ?? 'rect');
            $x = (float) ($obj['x'] ?? 0);
            $y = (float) ($obj['y'] ?? 0);
            $w = (float) ($obj['width'] ?? 160);
            $h = (float) ($obj['height'] ?? 80);
            $fill = self::safeColor($obj['fill'] ?? null, '#F8FAFC');
            $stroke = self::safeColor($obj['stroke'] ?? null, '#334155');
            $text = is_string($obj['text'] ?? null) ? self::esc($obj['text']) : '';

            if ($kind === 'ellipse') {
                $cx = $x + $w / 2.0;
                $cy = $y + $h / 2.0;
                $parts[] = sprintf(
                    '<ellipse data-id="%s" cx="%.2F" cy="%.2F" rx="%.2F" ry="%.2F" fill="%s" stroke="%s" stroke-width="1.5"/>',
                    $id, $cx, $cy, $w / 2.0, $h / 2.0, $fill, $stroke,
                );
            } elseif ($kind === 'line' || $kind === 'connector') {
                $pts = is_array($obj['points'] ?? null) ? $obj['points'] : [$x, $y, $x + 120, $y];
                $pairs = [];
                for ($i = 0; $i + 1 < count($pts); $i += 2) {
                    $pairs[] = sprintf('%.2F,%.2F', (float) $pts[$i], (float) $pts[$i + 1]);
                }
                $parts[] = sprintf(
                    '<polyline data-id="%s" points="%s" fill="none" stroke="%s" stroke-width="2"/>',
                    $id, implode(' ', $pairs), $stroke,
                );
            } else {
                $parts[] = sprintf(
                    '<rect data-id="%s" data-kind="%s" x="%.2F" y="%.2F" width="%.2F" height="%.2F" rx="6" fill="%s" stroke="%s" stroke-width="1.5"/>',
                    $id, self::esc($kind), $x, $y, $w, $h, $fill, $stroke,
                );
            }

            if ($text !== '') {
                $parts[] = sprintf(
                    '<text x="%.2F" y="%.2F" font-family="sans-serif" font-size="14" fill="#0F172A">%s</text>',
                    $x + 12.0, $y + 24.0, $text,
                );
            }
        }

        $parts[] = '</svg>';

        return implode("\n", $parts);
    }

    private static function safeColor(mixed $value, string $fallback): string
    {
        if (is_string($value) && preg_match('/\A(#[0-9a-fA-F]{3,8}|transparent)\z/', $value) === 1) {
            return $value;
        }

        return $fallback;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
