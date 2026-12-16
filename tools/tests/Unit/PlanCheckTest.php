<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PlanCheckTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';
    private const REGISTRY = 'architecture/evidence/20261216-task-sources.json';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/flexcrm-plan-check-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param list<string> $args */
    private function check(array $args, bool $valid, ?string $root = null): void
    {
        $process = new Process([PHP_BINARY, 'tools/bin/plan-check', ...$args], $root ?? self::ROOT, ['FLEXCRM_PROFILE' => 'm1-mvp']);
        $process->run();
        self::assertSame($valid ? 0 : 1, $process->getExitCode(), $process->getErrorOutput());
        if ($valid) {
            $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($report['passed']);
            self::assertSame(str_starts_with($args[0] ?? '', '--card=') ? 1 : 58, $report['task_cards']);
        }
    }

    public function testRegistryAndEvidence(): void
    {
        $this->check([], true);
        $evidence = $this->dir.'/evidence.json';
        $record = ['task_id' => 'E4.1a', 'profile' => 'm1-mvp', 'assertions' => 3, 'skipped' => 0];
        file_put_contents($evidence, json_encode($record, JSON_THROW_ON_ERROR));
        $this->check(['--evidence='.$evidence], true);
        foreach (['task_id' => 'E99.9', 'profile' => 'full', 'assertions' => 0, 'skipped' => 1] as $key => $value) {
            file_put_contents($evidence, json_encode([$key => $value] + $record, JSON_THROW_ON_ERROR));
            $this->check(['--evidence='.$evidence], false);
        }
    }

    public function testRejectsDuplicateIdsMissingEmptyOrEscapedSources(): void
    {
        mkdir($this->dir.'/tools/bin', 0700, true);
        mkdir($this->dir.'/architecture/evidence', 0700, true);
        foreach (['plan-check', 'workspace'] as $name) {
            copy(self::ROOT.'/tools/bin/'.$name, $this->dir.'/tools/bin/'.$name);
        }
        $records = json_decode(file_get_contents(self::ROOT.'/'.self::REGISTRY), true, flags: JSON_THROW_ON_ERROR);
        foreach ($records as $i => $entry) {
            $records[$i]['path'] = 'tools/bin/workspace';
        }
        $registry = $this->dir.'/'.self::REGISTRY;
        file_put_contents($registry, json_encode($records, JSON_THROW_ON_ERROR));
        $this->check([], true, $this->dir);
        file_put_contents($this->dir.'/empty.php', " \n");
        foreach ([['task_id' => $records[1]['task_id']], ['path' => 'missing.php'], ['path' => 'empty.php'], ['path' => 'tools/../tools/bin/workspace']] as $invalid) {
            file_put_contents($registry, json_encode([0 => $invalid + $records[0]] + $records, JSON_THROW_ON_ERROR));
            $this->check([], false, $this->dir);
        }
    }

    public function testExplicitCardHasTwoOrderedNonemptySectionsAndOwnEvidence(): void
    {
        $card = $this->dir.'/checkout.md';
        $evidence = $this->dir.'/evidence.json';
        $args = ['--card='.$card, '--evidence='.$evidence];
        $good = "## §1 Sources\n- Contracts\n## §2 Write set\n- Billing\n";
        $record = ['task_id' => 'checkout', 'profile' => 'm1-mvp', 'assertions' => 1, 'skipped' => 0];
        file_put_contents($evidence, json_encode($record, JSON_THROW_ON_ERROR));
        file_put_contents($card, $good);
        $this->check($args, true);
        foreach (["## §1 Reads\n- Contracts", "## §1 Reads\n ##\n## §2 Writes\n", $good.$good, "# E4.1a Checkout\n".$good] as $invalid) {
            file_put_contents($card, $invalid);
            $this->check($args, false);
        }
    }
}
