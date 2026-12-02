<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Runtime\Operations\{ManifestCompiler, ManifestCompilerConfig};
use FlexCrm\Modules\Audit\AuditModuleManifest;
use FlexCrm\Modules\Feed\FeedModuleManifest;
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Notifications\NotificationsModuleManifest;
use FlexCrm\Sdk\Attributes\{ExposeMcp, Operation};
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FeedSdkOperationsAndMcpNamesTest extends TestCase
{
    public function testAllFourModuleManifestsCompileCleanlyWithCanonicalMcpNamesAndNoSchemaCollisions(): void
    {
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();

        $messengerSpecs = $bridge->bridgeManifests([
            new MessengerModuleManifest(),
            new NotificationsModuleManifest(),
        ], 'messenger');
        $messengerCompiled = $compiler->compile(
            $messengerSpecs,
            new ManifestCompilerConfig('messenger', 'FlexCrm-', '2026-03-26'),
        );

        $feedSpecs = $bridge->bridgeManifests([
            new FeedModuleManifest(),
            new AuditModuleManifest(),
        ], 'feed');
        $feedCompiled = $compiler->compile(
            $feedSpecs,
            new ManifestCompilerConfig('feed', 'FlexCrm-', '2026-03-26'),
        );

        self::assertSame(24, $messengerCompiled->operationsCount);
        self::assertSame(21, $feedCompiled->operationsCount);

        $messengerMcp = json_decode($messengerCompiled->mcpToolsJson, true, flags: JSON_THROW_ON_ERROR);
        $feedMcp = json_decode($feedCompiled->mcpToolsJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(19, $messengerMcp['tools'] ?? []);
        self::assertCount(16, $feedMcp['tools'] ?? []);

        foreach ([
            MessengerModuleManifest::class,
            NotificationsModuleManifest::class,
            FeedModuleManifest::class,
            AuditModuleManifest::class,
        ] as $manifestClass) {
            $manifest = new $manifestClass();
            foreach ($manifest->operationClasses() as $opClass) {
                $ref = new ReflectionClass($opClass);
                self::assertCount(1, $ref->getAttributes(Operation::class));
                self::assertNotEmpty($ref->getMethod('execute')->getAttributes(\NoDiscard::class));
                foreach ($ref->getAttributes(ExposeMcp::class) as $mcpAttr) {
                    /** @var ExposeMcp $mcp */
                    $mcp = $mcpAttr->newInstance();
                    self::assertDoesNotMatchRegularExpression('/\./', $mcp->name);
                    self::assertMatchesRegularExpression(ExposeMcp::NAME_PATTERN, $mcp->name);
                }
            }
        }
    }
}
