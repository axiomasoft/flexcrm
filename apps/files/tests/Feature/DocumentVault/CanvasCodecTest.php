<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use PHPUnit\Framework\TestCase;
use Vaulter\Documents\Contracts\SupportsCollaboration;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;

final class CanvasCodecTest extends TestCase
{
    public function testCanvasDocumentTypeMetadataAndCollaborationContract(): void
    {
        $type = new CanvasDocumentType();

        self::assertSame('flexcrm/canvas', $type->key());
        self::assertSame(1, $type->schemaVersion());
        self::assertSame('flexcrm/canvas', $type->viewer()->key);
        self::assertTrue($type->features()->editable);
        self::assertTrue($type->features()->previewable);
        self::assertInstanceOf(SupportsCollaboration::class, $type);
        self::assertSame('yjs', $type->collaborationProtocol());
        self::assertSame('yjs-update-v2', $type->collaborationStateFormat());
        self::assertNull($type->projectFromState('binary-state'));
        self::assertSame(['schemaVersion' => 1, 'objects' => []], $type->defaultContent()->toArray());
    }

    public function testCodecAcceptsValidSceneAndComputesDeterministicHash(): void
    {
        $codec = new CanvasDocumentCodec();
        $frameId = UuidV7::generate();
        $stickyId = UuidV7::generate();
        $rectId = UuidV7::generate();
        $connId = UuidV7::generate();

        $raw = [
            'schemaVersion' => 1,
            'objects' => [
                ['id' => strtoupper($frameId), 'kind' => 'frame', 'x' => 10, 'y' => 20, 'width' => 400, 'height' => 300, 'text' => 'Frame 1', 'fill' => '#F8FAFC', 'stroke' => '#CBD5E1', 'zIndex' => 0],
                ['id' => $stickyId, 'kind' => 'sticky', 'x' => 40, 'y' => 60, 'width' => 180, 'height' => 120, 'text' => 'Note', 'fill' => '#FEF08A', 'frameId' => $frameId, 'zIndex' => 1],
                ['id' => $rectId, 'kind' => 'rect', 'x' => 260, 'y' => 60, 'width' => 120, 'height' => 80, 'fill' => '#DBEAFE', 'stroke' => '#2563EB', 'zIndex' => 2],
                ['id' => $connId, 'kind' => 'connector', 'x' => 0, 'y' => 0, 'points' => [220, 120, 260, 100], 'stroke' => '#334155', 'fromId' => $stickyId, 'toId' => $rectId, 'zIndex' => 3],
            ],
        ];

        $decodedA = $codec->decode($raw, 1);
        $decodedB = $codec->decode($raw, 1);

        self::assertSame($decodedA->contentHash(), $decodedB->contentHash());
        self::assertSame(strtolower($frameId), $decodedA->toArray()['objects'][0]['id']);
        self::assertGreaterThan(0, $decodedA->sizeInBytes());
    }

    public function testCodecRejectsDanglingConnectorDuplicateIdsAndInvalidPayloads(): void
    {
        $codec = new CanvasDocumentCodec();
        $idA = UuidV7::generate();
        $missingId = UuidV7::generate();

        // Dangling connector endpoint
        try {
            $codec->decode([
                'schemaVersion' => 1,
                'objects' => [
                    ['id' => $idA, 'kind' => 'connector', 'x' => 0, 'y' => 0, 'points' => [0, 0, 10, 10], 'fromId' => $missingId, 'toId' => null],
                ],
            ], 1);
            self::fail('Expected InvalidDocumentContentException for dangling connector.');
        } catch (InvalidDocumentContentException) {
            self::assertTrue(true);
        }

        // Duplicate object ID
        try {
            $codec->decode([
                'schemaVersion' => 1,
                'objects' => [
                    ['id' => $idA, 'kind' => 'rect', 'x' => 0, 'y' => 0],
                    ['id' => $idA, 'kind' => 'sticky', 'x' => 10, 'y' => 10],
                ],
            ], 1);
            self::fail('Expected InvalidDocumentContentException for duplicate ID.');
        } catch (InvalidDocumentContentException) {
            self::assertTrue(true);
        }

        // Unknown object kind
        try {
            $codec->decode([
                'schemaVersion' => 1,
                'objects' => [
                    ['id' => $idA, 'kind' => 'script', 'x' => 0, 'y' => 0],
                ],
            ], 1);
            self::fail('Expected InvalidDocumentContentException for unknown kind.');
        } catch (InvalidDocumentContentException) {
            self::assertTrue(true);
        }

        // Wrong schema version
        try {
            $codec->decode(['schemaVersion' => 2, 'objects' => []], 2);
            self::fail('Expected InvalidDocumentContentException for unsupported schemaVersion.');
        } catch (InvalidDocumentContentException) {
            self::assertTrue(true);
        }
    }

    public function testTemplateInstantiationCreatesFreshUuidsAndRemapsEndpoints(): void
    {
        $codec = new CanvasDocumentCodec();
        $copyA = CanvasDocumentCodec::instantiateTemplate('bpmn-flow');
        $copyB = CanvasDocumentCodec::instantiateTemplate('bpmn-flow');

        $decodedA = $codec->decode($copyA, 1)->toArray();
        $decodedB = $codec->decode($copyB, 1)->toArray();

        $idsA = array_column($decodedA['objects'], 'id');
        $idsB = array_column($decodedB['objects'], 'id');

        self::assertCount(5, $idsA);
        self::assertCount(5, $idsB);
        self::assertSame([], array_intersect($idsA, $idsB));

        $idSetA = array_flip($idsA);
        $connectorsA = array_values(array_filter($decodedA['objects'], static fn (array $o): bool => $o['kind'] === 'connector'));
        self::assertCount(2, $connectorsA);
        foreach ($connectorsA as $conn) {
            self::assertArrayHasKey($conn['fromId'], $idSetA);
            self::assertArrayHasKey($conn['toId'], $idSetA);
        }
    }
}
