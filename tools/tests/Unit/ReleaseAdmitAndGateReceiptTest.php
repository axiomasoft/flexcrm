<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use FlexCrm\Tools\Gate\EvidenceAttestor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

use function FlexCrm\Gate\expectedSuites;
use function FlexCrm\Gate\verifyReleaseReviews;
use function FlexCrm\Gate\writeJson;

use const FlexCrm\Gate\CELLS;
use const FlexCrm\Gate\GATE_STEPS;
use const FlexCrm\Gate\REVIEW_PREDICATE;
use const FlexCrm\Gate\REVIEW_ROLES;

require_once __DIR__.'/../../bin/release-admit';

final class ReleaseReviewFixture
{
    public static function preGate(string $candidate, string $acceptanceDigest, array $discovery): array
    {
        $steps = [];
        foreach (GATE_STEPS as $i => $name) {
            $steps[] = ['step' => $i + 1, 'name' => $name, 'status' => $i === array_key_last(GATE_STEPS) ? 'pending' : 'passed'];
        }
        return [
            'mode' => 'pre-signoff', 'purpose' => 'pre-signoff', 'profile' => 'm1-mvp', 'candidate_sha' => $candidate,
            'cells' => CELLS, 'run_id' => '01234567', 'steps' => $steps, 'passed' => false, 'release_eligible' => false,
            'acceptance_evidence_sha256' => $acceptanceDigest, 'receipts_verified' => count(expectedSuites()),
            'receipt_failures' => 0, 'skipped_tests' => 0, 'discovered_test_files' => $discovery['discovered_count'],
            'discovery_sha256' => $discovery['discovery_sha256'],
            's21_vendor_migration_paths' => 0, 'deptrac_violations' => 0, 'phpstan_collectors' => 9, 'phpstan_errors' => 0,
        ];
    }

    public static function sign(string $candidate, string $gateHash, array $firstDecision = []): array
    {
        $attestor = new EvidenceAttestor();
        $policy = ['executor' => 'unit-test-author', 'reviewers' => []];
        $document = ['candidate_sha' => $candidate, 'gate_pre_release_sha256' => $gateHash, 'reviewers' => []];
        foreach (REVIEW_ROLES as $i => $role) {
            $key = $attestor->generateKeyPair();
            $id = 'unit-test-reviewer-'.$i;
            $policy['reviewers'][$role] = [
                'id' => $id, 'family' => 'unit-test-family-'.$i, 'keyid' => $key['keyid'], 'public_key' => base64_encode($key['public_key']),
            ];
            $decision = ['role' => $role, 'reviewer' => $id, 'executor' => $policy['executor'], 'profile' => 'm1-mvp',
                'candidate_sha' => $candidate, 'gate_pre_release_sha256' => $gateHash, 'verdict' => 'APPROVED', 'blocking_findings' => 0];
            $document['reviewers'][$role] = $attestor->signInTotoStatement(
                [['name' => 'pre-gate.json', 'digest' => ['sha256' => $gateHash]]],
                $i === 0 ? array_replace($decision, $firstDecision) : $decision,
                $key['secret_key'], $key['keyid'], REVIEW_PREDICATE,
            );
        }
        return [$policy, $document];
    }
}

final class ReleaseAdmitAndGateReceiptTest extends TestCase
{
    public function testFullGateRecordsFailedStepAndOriginalExitCodeWithoutEvidence(): void
    {
        $receipt = tempnam(sys_get_temp_dir(), 'gate-failure-');
        self::assertIsString($receipt);
        $root = dirname(__DIR__, 3);
        $candidate = str_repeat('a', 40);
        try {
            $gate = new Process(['tools/bin/gate', '--mode=full', '--receipt-out='.$receipt], $root, [
                'FLEXCRM_GATE_PHP' => PHP_BINARY,
                'FLEXCRM_PROFILE' => 'm1-mvp',
                'FLEXCRM_RELEASE_EVIDENCE' => false,
                'FLEXCRM_TEST_RUN_ID' => '01234567',
                'CANDIDATE_SHA' => $candidate,
            ]);
            $status = $gate->run();
            self::assertNotSame(0, $status);
            self::assertStringContainsString('FLEXCRM_RELEASE_EVIDENCE is required', $gate->getErrorOutput());
            $failure = json_decode(file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($failure['passed']);
            self::assertFalse($failure['release_eligible']);
            self::assertSame($candidate, $failure['candidate_sha']);
            self::assertSame('01234567', $failure['run_id']);
            self::assertSame(12, $failure['failed_step']);
            self::assertSame($status, $failure['exit_code']);
            self::assertSame('failed', $failure['steps'][11]['status']);
        } finally {
            unlink($receipt);
        }
    }

    public static function invalidDecisions(): iterable
    {
        yield 'different candidate' => [['candidate_sha' => str_repeat('b', 40)]];
        yield 'different frozen receipt' => [['gate_pre_release_sha256' => str_repeat('c', 64)]];
        yield 'wrong profile' => [['profile' => 'full']];
        yield 'different role' => [['role' => 'security_oci_contracts']];
        yield 'another reviewer' => [['reviewer' => 'unit-test-reviewer-1']];
        yield 'different author' => [['executor' => 'another-unit-test-author']];
        yield 'rejected' => [['verdict' => 'REJECTED']];
        yield 'open finding' => [['blocking_findings' => 1]];
    }

    #[DataProvider('invalidDecisions')]
    public function testRejectsAnAuthenticSignatureThatDoesNotApproveThisRelease(array $override): void
    {
        $candidate = str_repeat('a', 40);
        $hash = str_repeat('d', 64);
        [$policy, $signoff] = ReleaseReviewFixture::sign($candidate, $hash, $override);
        $file = tempnam(sys_get_temp_dir(), 'unit-release-review-');
        self::assertIsString($file);
        try {
            writeJson($file, $signoff);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Missing approval');
            verifyReleaseReviews($file, $policy, 'm1-mvp', $candidate, $hash);
        } finally {
            unlink($file);
        }
    }

    public static function invalidRoster(): iterable
    {
        yield 'reviewer equals author' => ['executor'];
        yield 'same reviewer' => ['id'];
        yield 'same family' => ['family'];
        yield 'same signing key' => ['public_key'];
        yield 'same key ID' => ['keyid'];
    }

    #[DataProvider('invalidRoster')]
    public function testRequiresThreeIndependentReviewersInTheTrustedRoster(string $field): void
    {
        $candidate = str_repeat('a', 40);
        $hash = str_repeat('d', 64);
        [$policy, $signoff] = ReleaseReviewFixture::sign($candidate, $hash);
        [$first, $second] = REVIEW_ROLES;
        if ($field === 'executor') {
            $policy['executor'] = $policy['reviewers'][$first]['id'];
        } else {
            $policy['reviewers'][$second][$field] = $policy['reviewers'][$first][$field];
        }
        $file = tempnam(sys_get_temp_dir(), 'unit-release-review-');
        self::assertIsString($file);
        try {
            writeJson($file, $signoff);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('independent');
            verifyReleaseReviews($file, $policy, 'm1-mvp', $candidate, $hash);
        } finally {
            unlink($file);
        }
    }
}
