<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class TimelineWriteOwnershipTest extends TestCase
{
    public function testOnlyTimelineWriterMutatesTimelineTables(): void
    {
        $root = dirname(__DIR__, 5);
        $writers = [];
        foreach (['apps', 'modules', 'packages'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory));
            foreach ($files as $file) {
                $path = $file->getPathname();
                if ($file->getExtension() !== 'php' || preg_match('~/(?:tests?|vendor|storage)/~', $path) === 1) {
                    continue;
                }
                $source = file_get_contents($path);
                self::assertIsString($source);
                if (!str_contains($source, 'crm_timeline')) {
                    continue;
                }
                foreach (PhpToken::tokenize($source) as $token) {
                    if ($token->is([T_ENCAPSED_AND_WHITESPACE, T_CONSTANT_ENCAPSED_STRING])
                        && preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|MERGE\s+INTO)\s+(?:ONLY\s+)?(?:"?crm"?\.)?"?crm_timeline(?:_targets)?\b/i', $token->text) === 1) {
                        $writers[substr($path, strlen($root) + 1)] = true;
                    }
                }
            }
        }

        self::assertSame(['modules/crm/Sales/src/Infrastructure/Persistence/Repositories/TimelineWriter.php'], array_keys($writers));
    }
}
