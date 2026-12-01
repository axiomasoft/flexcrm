<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use PHPUnit\Framework\TestCase;

final class SheetBootAndArchitectureComplianceTest extends TestCase
{
    public function testDeptracLayerBoundariesAndCleanArchitectureCapsHoldAcrossSpreadsheets(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $rel = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);
            $lines = count(file($path) ?: []);

            preg_match_all('/^use\s+([^;\s]+)\s*;/m', $source, $matches);
            $imports = $matches[1];

            if (str_starts_with($rel, 'Contracts/')) {
                foreach ($imports as $import) {
                    self::assertStringStartsNotWith('Vaulter\\', $import, "$rel violates Contracts: []");
                    self::assertStringStartsNotWith('FlexChassis\\', $import, "$rel violates Contracts: []");
                    self::assertStringStartsNotWith('Illuminate\\', $import, "$rel violates Contracts: []");
                }
            } elseif (str_starts_with($rel, 'Domain/')) {
                foreach ($imports as $import) {
                    self::assertStringStartsNotWith('Vaulter\\', $import, "$rel leaks Vaulter into Domain");
                    self::assertStringStartsNotWith('Illuminate\\', $import, "$rel leaks Framework into Domain");
                    self::assertStringStartsNotWith('FlexChassis\\Wire\\', $import, "$rel leaks Wire into Domain");
                    self::assertStringNotContainsString('\\Infrastructure\\', $import, "$rel leaks Infrastructure into Domain");
                    self::assertStringNotContainsString('\\Application\\', $import, "$rel leaks Application into Domain");
                }
            } elseif (str_starts_with($rel, 'Application/')) {
                foreach ($imports as $import) {
                    self::assertStringStartsNotWith('Vaulter\\', $import, "$rel leaks Vaulter into Application");
                    self::assertStringStartsNotWith('Illuminate\\', $import, "$rel leaks Framework into Application");
                    self::assertStringStartsNotWith('FlexChassis\\Wire\\', $import, "$rel leaks Wire into Application");
                    self::assertStringNotContainsString('\\Infrastructure\\', $import, "$rel leaks Infrastructure into Application");
                }
                if (str_ends_with($rel, 'Action.php')) {
                    self::assertLessThanOrEqual(150, $lines, "$rel exceeds Action 150 LOC");
                }
                if (str_ends_with($rel, 'Service.php')) {
                    self::assertLessThanOrEqual(300, $lines, "$rel exceeds Service 300 LOC");
                }
            }

            if (str_ends_with($rel, 'ServiceProvider.php')) {
                self::assertLessThanOrEqual(80, $lines, "$rel exceeds ServiceProvider 80 LOC");
                self::assertDoesNotMatchRegularExpression('/\b(?:DB|Http|Redis|Storage)::|->(?:getPdo|connect)\s*\(/', $source);
            }
            if (str_contains($rel, 'Infrastructure/Persistence/Repositories/')) {
                self::assertLessThanOrEqual(300, $lines, "$rel exceeds Repository 300 LOC");
            }
            self::assertLessThanOrEqual(400, $lines, "$rel exceeds 400 LOC");

            if (preg_match_all('/->table\(\s*[\'"]([^\'"]+)[\'"]/', $source, $tableMatches)) {
                foreach ($tableMatches[1] as $table) {
                    self::assertMatchesRegularExpression('/^(?:files\.)?v_sheets_/', $table, "$rel queries unowned table via QueryBuilder: $table");
                }
            }
        }
    }

    public function testProjectionTriggerFiltersCellsByTenantAndBuildId(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2).'/src/Infrastructure/Persistence/Schema/SheetProjectionReadyTrigger.php');
        self::assertStringContainsString('WHERE tenant_id = NEW.tenant_id AND build_id = NEW.build_id OFFSET 250000', $sql);
    }
}
