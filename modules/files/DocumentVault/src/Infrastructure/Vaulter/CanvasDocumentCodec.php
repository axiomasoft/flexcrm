<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Vaulter\Documents\Content\OpaqueContent;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;

final readonly class CanvasDocumentCodec implements DocumentCodec
{
    public const int SCHEMA_VERSION = 1;
    public const int MAX_OBJECTS = 2000;
    public const int MAX_SIZE_BYTES = 2_097_152;
    public const int MAX_TEXT_LENGTH = 4000;
    public const float MAX_COORD = 100_000.0;

    /** @var list<string> */
    public const array ALLOWED_KINDS = ['frame', 'sticky', 'rect', 'ellipse', 'text', 'line', 'connector'];

    /** @var list<string> */
    public const array SUPPORTED_TEMPLATES = ['blank', 'kanban-sketch', 'bpmn-flow', 'retro-board'];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string COLOR_PATTERN = '/\A(#[0-9a-fA-F]{3,8}|transparent)\z/';

    /** @var list<string> */
    private const array ALLOWED_OBJECT_KEYS = [
        'id', 'kind', 'x', 'y', 'width', 'height', 'text', 'fill', 'stroke',
        'points', 'fromId', 'toId', 'frameId', 'zIndex', 'locked',
    ];

    /** @return array{schemaVersion: int, objects: list<array<string, mixed>>} */
    public static function emptyScene(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'objects' => [],
        ];
    }

    /**
     * Clone a template from the immutable Files registry with fresh UUIDv7 object IDs
     * and remapped connector/frame endpoints.
     *
     * @return array{schemaVersion: int, objects: list<array<string, mixed>>}
     */
    public static function instantiateTemplate(?string $templateId): array
    {
        $key = $templateId ?? 'blank';
        if (!in_array($key, self::SUPPORTED_TEMPLATES, true)) {
            throw InvalidDocumentContentException::notAnObject();
        }

        $blueprint = self::templateBlueprint($key);
        if ($blueprint === []) {
            return self::emptyScene();
        }

        $idMap = [];
        foreach ($blueprint as $obj) {
            $idMap[$obj['id']] = UuidV7::generate();
        }

        $objects = [];
        foreach ($blueprint as $obj) {
            $cloned = $obj;
            $cloned['id'] = $idMap[$obj['id']];
            if (isset($cloned['fromId']) && is_string($cloned['fromId'])) {
                $cloned['fromId'] = $idMap[$cloned['fromId']] ?? null;
            }
            if (isset($cloned['toId']) && is_string($cloned['toId'])) {
                $cloned['toId'] = $idMap[$cloned['toId']] ?? null;
            }
            if (isset($cloned['frameId']) && is_string($cloned['frameId'])) {
                $cloned['frameId'] = $idMap[$cloned['frameId']] ?? null;
            }
            $objects[] = $cloned;
        }

        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'objects' => $objects,
        ];
    }

    public function decode(array $raw, int $schemaVersion): DocumentContent
    {
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw InvalidDocumentContentException::notAnObject();
        }
        if (array_is_list($raw) && $raw !== []) {
            throw InvalidDocumentContentException::notAnObject();
        }
        $allowedTop = ['schemaVersion', 'objects'];
        if (array_diff(array_keys($raw), $allowedTop) !== []) {
            throw InvalidDocumentContentException::notAnObject();
        }
        if (($raw['schemaVersion'] ?? null) !== self::SCHEMA_VERSION) {
            throw InvalidDocumentContentException::notAnObject();
        }
        if (!isset($raw['objects']) || !is_array($raw['objects']) || !array_is_list($raw['objects'])) {
            throw InvalidDocumentContentException::notAnObject();
        }
        if (count($raw['objects']) > self::MAX_OBJECTS) {
            throw InvalidDocumentContentException::tooLargeBytes(count($raw['objects']), self::MAX_OBJECTS);
        }

        $normalized = [];
        $ids = [];
        foreach ($raw['objects'] as $item) {
            if (!is_array($item) || (array_is_list($item) && $item !== [])) {
                throw InvalidDocumentContentException::notAnObject();
            }
            if (array_diff(array_keys($item), self::ALLOWED_OBJECT_KEYS) !== []) {
                throw InvalidDocumentContentException::notAnObject();
            }
            $obj = $this->normalizeObject($item);
            if (isset($ids[$obj['id']])) {
                throw InvalidDocumentContentException::duplicateBlockId($obj['id']);
            }
            $ids[$obj['id']] = true;
            $normalized[] = $obj;
        }

        // Referential integrity: connector endpoints and frameId must reference existing objects in the scene.
        foreach ($normalized as $obj) {
            foreach (['fromId', 'toId', 'frameId'] as $refKey) {
                if (isset($obj[$refKey]) && is_string($obj[$refKey]) && !isset($ids[$obj[$refKey]])) {
                    throw InvalidDocumentContentException::notAnObject();
                }
            }
        }

        $payload = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'objects' => $normalized,
        ];

        $content = OpaqueContent::fromArray($payload);
        if ($content->sizeInBytes() > self::MAX_SIZE_BYTES) {
            throw InvalidDocumentContentException::tooLargeBytes($content->sizeInBytes(), self::MAX_SIZE_BYTES);
        }

        return $content;
    }

    public function maxSizeBytes(): ?int
    {
        return self::MAX_SIZE_BYTES;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizeObject(array $item): array
    {
        $id = $item['id'] ?? null;
        if (!is_string($id) || preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw InvalidDocumentContentException::notAnObject();
        }
        $kind = $item['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::ALLOWED_KINDS, true)) {
            throw InvalidDocumentContentException::notAnObject();
        }

        $out = [
            'id' => strtolower($id),
            'kind' => $kind,
            'x' => $this->coord($item['x'] ?? null),
            'y' => $this->coord($item['y'] ?? null),
        ];

        foreach (['width', 'height'] as $dim) {
            if (array_key_exists($dim, $item) && $item[$dim] !== null) {
                $val = $this->coord($item[$dim]);
                if ($val < 0) {
                    throw InvalidDocumentContentException::notAnObject();
                }
                $out[$dim] = $val;
            }
        }

        if (array_key_exists('text', $item) && $item['text'] !== null) {
            if (!is_string($item['text']) || mb_strlen($item['text']) > self::MAX_TEXT_LENGTH) {
                throw InvalidDocumentContentException::notAnObject();
            }
            $out['text'] = $item['text'];
        }

        foreach (['fill', 'stroke'] as $colorKey) {
            if (array_key_exists($colorKey, $item) && $item[$colorKey] !== null) {
                if (!is_string($item[$colorKey]) || preg_match(self::COLOR_PATTERN, $item[$colorKey]) !== 1) {
                    throw InvalidDocumentContentException::notAnObject();
                }
                $out[$colorKey] = $item[$colorKey];
            }
        }

        if (array_key_exists('points', $item) && $item['points'] !== null) {
            if (!is_array($item['points']) || !array_is_list($item['points']) || count($item['points']) > 100 || count($item['points']) % 2 !== 0) {
                throw InvalidDocumentContentException::notAnObject();
            }
            $pts = [];
            foreach ($item['points'] as $p) {
                $pts[] = $this->coord($p);
            }
            $out['points'] = $pts;
        }

        foreach (['fromId', 'toId', 'frameId'] as $refKey) {
            if (array_key_exists($refKey, $item)) {
                if ($item[$refKey] === null) {
                    $out[$refKey] = null;
                } elseif (is_string($item[$refKey]) && preg_match(self::UUID_PATTERN, $item[$refKey]) === 1) {
                    $out[$refKey] = strtolower($item[$refKey]);
                } else {
                    throw InvalidDocumentContentException::notAnObject();
                }
            }
        }

        if (array_key_exists('zIndex', $item) && $item['zIndex'] !== null) {
            if (!is_int($item['zIndex'])) {
                throw InvalidDocumentContentException::notAnObject();
            }
            $out['zIndex'] = $item['zIndex'];
        }

        if (array_key_exists('locked', $item) && $item['locked'] !== null) {
            if (!is_bool($item['locked'])) {
                throw InvalidDocumentContentException::notAnObject();
            }
            $out['locked'] = $item['locked'];
        }

        return $out;
    }

    private function coord(mixed $value): int|float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs((float) $value) > self::MAX_COORD) {
            throw InvalidDocumentContentException::notAnObject();
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private static function templateBlueprint(string $key): array
    {
        return match ($key) {
            'blank' => [],
            'kanban-sketch' => [
                ['id' => '00000000-0000-7000-8000-000000000101', 'kind' => 'frame', 'x' => 40, 'y' => 40, 'width' => 280, 'height' => 420, 'text' => 'К выполнению', 'fill' => '#F8FAFC', 'stroke' => '#CBD5E1', 'zIndex' => 0],
                ['id' => '00000000-0000-7000-8000-000000000102', 'kind' => 'frame', 'x' => 360, 'y' => 40, 'width' => 280, 'height' => 420, 'text' => 'В работе', 'fill' => '#F8FAFC', 'stroke' => '#CBD5E1', 'zIndex' => 1],
                ['id' => '00000000-0000-7000-8000-000000000103', 'kind' => 'sticky', 'x' => 64, 'y' => 96, 'width' => 220, 'height' => 120, 'text' => 'Новая идея', 'fill' => '#FEF08A', 'stroke' => '#CA8A04', 'frameId' => '00000000-0000-7000-8000-000000000101', 'zIndex' => 2],
            ],
            'bpmn-flow' => [
                ['id' => '00000000-0000-7000-8000-000000000201', 'kind' => 'ellipse', 'x' => 80, 'y' => 160, 'width' => 64, 'height' => 64, 'text' => 'Старт', 'fill' => '#DCFCE7', 'stroke' => '#16A34A', 'zIndex' => 0],
                ['id' => '00000000-0000-7000-8000-000000000202', 'kind' => 'rect', 'x' => 220, 'y' => 152, 'width' => 180, 'height' => 80, 'text' => 'Обработка', 'fill' => '#DBEAFE', 'stroke' => '#2563EB', 'zIndex' => 1],
                ['id' => '00000000-0000-7000-8000-000000000203', 'kind' => 'ellipse', 'x' => 480, 'y' => 160, 'width' => 64, 'height' => 64, 'text' => 'Финиш', 'fill' => '#FEE2E2', 'stroke' => '#DC2626', 'zIndex' => 2],
                ['id' => '00000000-0000-7000-8000-000000000204', 'kind' => 'connector', 'x' => 0, 'y' => 0, 'points' => [144, 192, 220, 192], 'stroke' => '#334155', 'fromId' => '00000000-0000-7000-8000-000000000201', 'toId' => '00000000-0000-7000-8000-000000000202', 'zIndex' => 3],
                ['id' => '00000000-0000-7000-8000-000000000205', 'kind' => 'connector', 'x' => 0, 'y' => 0, 'points' => [400, 192, 480, 192], 'stroke' => '#334155', 'fromId' => '00000000-0000-7000-8000-000000000202', 'toId' => '00000000-0000-7000-8000-000000000203', 'zIndex' => 4],
            ],
            'retro-board' => [
                ['id' => '00000000-0000-7000-8000-000000000301', 'kind' => 'frame', 'x' => 40, 'y' => 40, 'width' => 300, 'height' => 360, 'text' => 'Что получилось', 'fill' => '#F0FDF4', 'stroke' => '#86EFAC', 'zIndex' => 0],
                ['id' => '00000000-0000-7000-8000-000000000302', 'kind' => 'frame', 'x' => 380, 'y' => 40, 'width' => 300, 'height' => 360, 'text' => 'Что улучшить', 'fill' => '#FEF2F2', 'stroke' => '#FCA5A5', 'zIndex' => 1],
            ],
        };
    }
}
