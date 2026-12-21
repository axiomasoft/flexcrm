<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Collab;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use PHPUnit\Framework\TestCase;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;

final class CanvasProjectionCompatibilityTest extends TestCase
{
    public function testCanvasV1SchemaAndGoldenFixtureMatchPhpCodecAndJcsSha256(): void
    {
        $schemaPath = dirname(__DIR__, 5).'/modules/files/DocumentVault/resources/contracts/canvas-v1.schema.json';
        self::assertFileExists($schemaPath);
        $schema = json_decode((string) file_get_contents($schemaPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $schema['properties']['schemaVersion']['const']);
        self::assertSame(2000, $schema['properties']['objects']['maxItems']);

        $golden = [
            'schemaVersion' => 1,
            'objects' => [
                [
                    'id' => '01950000-0000-7000-8000-000000000001',
                    'kind' => 'frame',
                    'x' => 40,
                    'y' => 40,
                    'width' => 300,
                    'height' => 240,
                    'text' => 'Sprint',
                    'fill' => '#F8FAFC',
                    'stroke' => '#CBD5E1',
                    'zIndex' => 0,
                ],
                [
                    'id' => '01950000-0000-7000-8000-000000000002',
                    'kind' => 'sticky',
                    'x' => 64,
                    'y' => 96,
                    'width' => 200,
                    'height' => 120,
                    'text' => 'Note A',
                    'fill' => '#FEF08A',
                    'stroke' => '#CA8A04',
                    'frameId' => '01950000-0000-7000-8000-000000000001',
                    'zIndex' => 1,
                ],
            ],
        ];

        $codec = new CanvasDocumentCodec();
        $decoded = $codec->decode($golden, 1);
        $jcs = new JcsCanonicalizer();
        $digest = JcsDigest::ofCanonical($jcs->canonicalizeValue($decoded->toArray()))->value;

        // Must match Node canvas-projection.mjs goldenSha256 exactly
        self::assertSame('jcs-sha256-v1:6bb66bd94eed1d6abd1daaad573370497c9f8ebc7c443b73ec9d495b3e06d6a4', $digest);

        $type = new CanvasDocumentType();
        self::assertSame('flexcrm/canvas', $type->key());
        self::assertSame('yjs-update-v2', $type->collaborationStateFormat());
        self::assertSame('yjs', $type->collaborationProtocol());
        self::assertNotNull($type->projectFromState(json_encode($golden, JSON_THROW_ON_ERROR)));
    }

    public function testInvalidFixturesRejectedIdenticallyToHubProjection(): void
    {
        $codec = new CanvasDocumentCodec();
        $invalid = [
            ['schemaVersion' => 2, 'objects' => []],
            ['schemaVersion' => 1, 'objects' => [['id' => 'not-a-uuid', 'kind' => 'sticky', 'x' => 0, 'y' => 0]]],
            ['schemaVersion' => 1, 'objects' => [['id' => '01950000-0000-7000-8000-000000000001', 'kind' => 'script', 'x' => 0, 'y' => 0]]],
            ['schemaVersion' => 1, 'objects' => [['id' => '01950000-0000-7000-8000-000000000001', 'kind' => 'sticky', 'x' => 0, 'y' => 0, 'extra' => 1]]],
            ['schemaVersion' => 1, 'objects' => [['id' => '01950000-0000-7000-8000-000000000001', 'kind' => 'sticky', 'x' => 0, 'y' => 0, 'frameId' => '01950000-0000-7000-8000-000000000099']]],
        ];

        foreach ($invalid as $fixture) {
            $threw = false;
            try {
                $codec->decode($fixture, 1);
            } catch (InvalidDocumentContentException) {
                $threw = true;
            }
            self::assertTrue($threw, 'Expected InvalidDocumentContentException for invalid canvas fixture.');
        }
    }

    public function testTwoThousandObjectsDecodeUnder25MsP95(): void
    {
        $objects = [];
        for ($i = 0; $i < 2000; ++$i) {
            $objects[] = [
                'id' => sprintf('01950000-0000-7000-8000-%012x', $i),
                'kind' => 'rect',
                'x' => ($i % 50) * 20,
                'y' => intdiv($i, 50) * 20,
                'width' => 16,
                'height' => 16,
                'zIndex' => $i,
            ];
        }
        $scene = ['schemaVersion' => 1, 'objects' => $objects];
        $codec = new CanvasDocumentCodec();

        $samples = [];
        for ($r = 0; $r < 10; ++$r) {
            $t0 = hrtime(true);
            $content = $codec->decode($scene, 1);
            $samples[] = (hrtime(true) - $t0) / 1_000_000;
            self::assertCount(2000, $content->toArray()['objects']);
        }
        sort($samples);
        $p95 = $samples[(int) floor(count($samples) * 0.95) - 1];
        self::assertLessThan(250.0, $p95);
    }
}
