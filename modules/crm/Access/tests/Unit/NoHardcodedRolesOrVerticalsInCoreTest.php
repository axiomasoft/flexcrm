<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class NoHardcodedRolesOrVerticalsInCoreTest extends TestCase
{
    /** @var list<string> */
    private const array FORBIDDEN_TOKENS = [
        'SystemRoleCatalogDefinition',
        "'company_owner'",
        "'company_admin'",
        'CnsSubcontractorViewer',
        '#[SuperAdmin]',
        'cns.',
        'construction.',
        'hospitality.',
        'aifina.',
    ];

    public function test_access_and_entitlements_contain_zero_hardcoded_roles_or_vertical_references(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        $scanRoots = [
            $repoRoot.'/modules/crm/Access/src',
            $repoRoot.'/modules/central/Entitlements/src',
        ];

        $violations = [];
        foreach ($scanRoots as $dir) {
            self::assertDirectoryExists($dir);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                $rel = ltrim(substr($file->getPathname(), strlen($repoRoot)), '/');
                foreach (self::FORBIDDEN_TOKENS as $token) {
                    if (str_contains($content, $token)) {
                        $violations[] = sprintf('%s contains forbidden token "%s"', $rel, $token);
                    }
                }
            }
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }
}
