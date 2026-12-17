<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;

require_once __DIR__.'/FeatureContractsBaseline.php';

final class FeatureContractsBaselineTest extends TestCase
{
    public static function releaseInputs(): iterable
    {
        foreach (['CANDIDATE_SHA', 'FLEXCRM_RELEASE_EVIDENCE', 'FLEXCRM_RELEASE_INDEX_SHA256',
            'FLEXCRM_SUPERVISOR_STATE_DIR', 'FLEXCRM_ATTEST_ED25519_KEY_FILE', 'FLEXCRM_ACCEPTANCE_BATCH'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('releaseInputs')]
    public function testRejectsMixedReleaseInputs(string $name): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F0.2 cannot be used with '.$name);
        $this->withArchive($name);
    }

    public function testRejectsAnAlteredArchiveBeforeExtraction(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F0.2 archive digest mismatch');
        $this->withArchive(null);
    }

    public function testRejectsAnEmptyArchiveBeforeExtraction(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('F0.2 archive digest mismatch');
        $this->withArchive(null, '');
    }

    public function testWithoutF02RequiresTheSupervisorBaseline(): void
    {
        $state = sys_get_temp_dir().'/f02-supervisor-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($state, 0700));
        $archive = getenv('FLEXCRM_F02_CONTRACTS_ARCHIVE');
        $supervisor = getenv('FLEXCRM_SUPERVISOR_STATE_DIR');
        $previousEnv = $_ENV;
        try {
            putenv('FLEXCRM_F02_CONTRACTS_ARCHIVE');
            putenv('FLEXCRM_SUPERVISOR_STATE_DIR='.$state);
            unset($_ENV['FLEXCRM_F02_CONTRACTS_ARCHIVE']);
            $_ENV['FLEXCRM_SUPERVISOR_STATE_DIR'] = $state;
            FeatureContractsBaseline::extract($state.'/contracts');
            self::fail('A missing supervisor baseline was accepted');
        } catch (ProcessFailedException $exception) {
            self::assertStringContainsString('Missing JSON: '.$state.'/preflight-baseline.json', $exception->getMessage());
            self::assertSame(['.', '..'], scandir($state));
        } finally {
            $_ENV = $previousEnv;
            putenv($archive === false ? 'FLEXCRM_F02_CONTRACTS_ARCHIVE' : 'FLEXCRM_F02_CONTRACTS_ARCHIVE='.$archive);
            putenv($supervisor === false ? 'FLEXCRM_SUPERVISOR_STATE_DIR' : 'FLEXCRM_SUPERVISOR_STATE_DIR='.$supervisor);
            rmdir($state);
        }
    }

    private function withArchive(?string $releaseVariable, string $contents = 'tampered snapshot'): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'f02-');
        self::assertIsString($archive);
        $output = $archive.'-contracts';
        $original = [];
        try {
            foreach (['FLEXCRM_F02_CONTRACTS_ARCHIVE', ...array_keys(iterator_to_array(self::releaseInputs()))] as $name) {
                $original[$name] = getenv($name);
                putenv($name);
            }
            file_put_contents($archive, $contents);
            putenv('FLEXCRM_F02_CONTRACTS_ARCHIVE='.$archive);
            if ($releaseVariable !== null) {
                putenv($releaseVariable.'=present');
            }
            FeatureContractsBaseline::extract($output);
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
            unlink($archive);
            if (is_dir($output)) {
                self::assertSame(['.', '..'], scandir($output));
                rmdir($output);
            }
        }
    }
}
