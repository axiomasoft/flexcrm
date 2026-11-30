<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use PHPUnit\Framework\TestCase;

final class TestRunJournalTest extends TestCase
{
    public function testJournalPersistsPhysicalIdentityAndIgnoresATornRecord(): void
    {
        $root = sys_get_temp_dir().'/journal-test-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $journal = new TestRunJournal(TestGuardConfig::forPrefix('unit'), $root);
        $path = $journal->path('1234abcd');
        try {
            self::assertSame([], iterator_to_array($journal->entries()));
            $journal->append('1234abcd', 'unit_test_1234abcd_cp', 13123, 4242, '127.0.0.1');
            file_put_contents($path, '{"torn"', FILE_APPEND);
            $journal->append('1234abcd', 'unit_test_1234abcd_tpl_v1', 13124, 4242, '127.0.0.1');
            $records = iterator_to_array($journal->entries(), preserve_keys: false);
            self::assertCount(2, $records);
            self::assertSame(13124, $records[1]['oid']);
            self::assertSame('1234abcd', $records[0]['run']);
            self::assertSame(13123, $records[0]['oid']);
            self::assertSame(4242, $records[0]['pid']);
            self::assertSame(TestRunJournal::localOwner(), $records[0]['owner']);
        } finally {
            if (is_file($path)) {
                unlink($path);
                rmdir(dirname($path));
            }
            rmdir($root);
        }
    }
}
