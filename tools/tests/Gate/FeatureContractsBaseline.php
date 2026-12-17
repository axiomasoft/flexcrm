<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\TextUI\Configuration\Registry;
use Symfony\Component\Process\Process;

use function FlexCrm\Gate\baselineMembers;
use function FlexCrm\Gate\checked;
use function FlexCrm\Gate\json;
use function FlexCrm\Gate\requireThat;

use const FlexCrm\Gate\ROOT;

require_once __DIR__.'/../../bin/extract-contracts-baseline';

final class FeatureContractsBaseline
{
    // F0.2, plan/crm-func/evidence/catalog.md. Only the pre-release feature suite may use this snapshot.
    private const REVISION = '4694c8897bc653f048c2502b7de242e9959b7d96';
    private const TREE = '75e86dc1c54979f974a910ee2b4a476efef41577';
    private const ARCHIVE_SHA256 = '8894d62d44f71bcc52786c269fccb007594618bb13a8184320a698a543b555c7';

    public static function extract(string $output): void
    {
        $archive = getenv('FLEXCRM_F02_CONTRACTS_ARCHIVE');
        if ($archive === false) {
            (new Process([PHP_BINARY, 'tools/bin/extract-contracts-baseline', '--out='.$output], ROOT))->mustRun();

            return;
        }

        foreach (['CANDIDATE_SHA', 'FLEXCRM_RELEASE_EVIDENCE', 'FLEXCRM_RELEASE_INDEX_SHA256',
            'FLEXCRM_SUPERVISOR_STATE_DIR', 'FLEXCRM_ATTEST_ED25519_KEY_FILE', 'FLEXCRM_ACCEPTANCE_BATCH'] as $name) {
            requireThat(getenv($name) === false, 'F0.2 cannot be used with '.$name);
        }
        requireThat(is_file($archive) && !is_link($archive), 'Expected a regular F0.2 archive');
        requireThat(!file_exists($output) && !is_link($output) && mkdir($output, 0700), 'Expected a fresh test directory');
        $copy = $output.'/contracts-pre-plan.tar';
        try {
            requireThat(copy($archive, $copy) && hash_file('sha256', $copy) === self::ARCHIVE_SHA256, 'F0.2 archive digest mismatch');
            requireThat(!file_exists('/var/lib/flexcrm-supervisor/preflight-baseline.json'), 'A supervisor baseline already exists');
            self::assertPreReleaseSuite();
            $members = baselineMembers($copy);
            $files = array_keys(array_filter($members, static fn (array $item): bool => $item['type'] === '-'));
            $expected = explode("\n", trim(checked(['git', 'ls-tree', '-r', '--name-only', self::REVISION, '--', 'contracts'])));
            sort($files, SORT_STRING);
            sort($expected, SORT_STRING);
            requireThat($files !== [] && $files === $expected, 'F0.2 contracts inventory mismatch');
            checked(['tar', '--extract', '--no-same-owner', '--no-same-permissions', '-f', $copy, '-C', $output]);
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
    }

    private static function assertPreReleaseSuite(): void
    {
        $config = Registry::get();
        requireThat(getenv('APP_ENV') === 'testing' && getenv('CHASSIS_UNIT_TEST') === '0'
            && $config->hasConfigurationFile()
            && in_array(basename($config->configurationFile()), ['feature-apps-crm.xml', 'feature-apps-files.xml'], true),
            'F0.2 is limited to direct feature-apps runs');
        $progress = json(ROOT.'/plan/crm-func/progress.json');
        requireThat(($progress['F0.2']['state'] ?? null) === 'accepted'
            && ($progress['F10.3']['state'] ?? null) !== 'accepted'
            && trim(checked(['git', 'rev-parse', '--is-shallow-repository'])) === 'false'
            && trim(checked(['git', 'tag', '--list'])) === '', 'F0.2 requires the first-release checkout');
        requireThat(trim(checked(['git', 'rev-parse', self::REVISION.':contracts'])) === self::TREE, 'Unexpected F0.2 contracts tree');
    }
}
