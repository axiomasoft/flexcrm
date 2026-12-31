<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FlexCMS\Panels\Registries\AppPlacementRegistry;
use FlexCrm\Tools\Manifest\CrossCellShellSnapshotCompiler;
use PHPUnit\Framework\TestCase;

final class CrossCellShellSnapshotCompilerTest extends TestCase
{
    public function testCompilesAll36ModulesAndMatchesCommittedSnapshot(): void
    {
        $root = dirname(__DIR__, 3);
        $snapshotPath = $root.'/'.CrossCellShellSnapshotCompiler::DEFAULT_OUTPUT_PATH;
        self::assertFileExists($snapshotPath);

        $compiler = new CrossCellShellSnapshotCompiler();
        $compiled = $compiler->compile($root);
        $compiledJson = $compiler->compileJson($root);

        self::assertSame('ui-bootstrap/v1', $compiled['schema_version']);
        self::assertSame(36, $compiled['modules_count']);
        self::assertCount(36, $compiled['modules']);
        self::assertSame(
            ['global', 'plan_app', 'account', 'company', 'department', 'active_role', 'user'],
            $compiled['settings_hierarchy']['levels'],
        );
        self::assertSame('global', $compiled['settings_hierarchy']['default_level']);

        $placementRegistry = (new AppPlacementRegistry())->loadFromSnapshotArray($compiled);
        $ids = array_map(static fn ($p): string => $p->placementId, $placementRegistry->all());
        self::assertContains('messenger.nav.chats', $ids);
        self::assertContains('feed.nav.stream', $ids);
        self::assertContains('files.nav.drive', $ids);
        self::assertContains('ai.nav.assistant', $ids);

        $committed = (string) file_get_contents($snapshotPath);
        self::assertSame($compiledJson, $committed, 'Committed contracts/crm/shell-bootstrap-snapshot.json is stale; re-run php tools/bin/compile-shell-snapshot.');
    }
}
