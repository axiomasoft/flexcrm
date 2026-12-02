<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
use FlexCrm\Tools\Gate\EvidenceAttestor;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class EvidenceAttestorDsseTest extends TestCase
{
    private EvidenceAttestor $attestor;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->attestor = new EvidenceAttestor();
        $this->tempDir = sys_get_temp_dir().'/flexcrm-attest-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
    }

    protected function tearDown(): void
    {
        if (! is_dir($this->tempDir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->tempDir);
    }

    public function test_positive_signs_and_verifies_intoto_v1_jcs_dsse_v1_ed25519_envelope_and_capabilities_lock(): void
    {
        $keyPair = $this->attestor->generateKeyPair();
        $candidateSha = str_repeat('a1', 20);

        $bundle = $this->attestor->writeAttestationBundle(
            outDir: $this->tempDir,
            candidateSha: $candidateSha,
            capabilities: [
                ['id' => 'wire.crm.sales', 'owner_cell' => 'crm', 'evidence_tier' => 5],
                ['id' => 'wire.cp.entitlements', 'owner_cell' => 'central', 'evidence_tier' => 'bound_live'],
                ['id' => 'mcp.sales.deals', 'owner_cell' => 'crm', 'evidence_tier' => 2],
            ],
            gateReceipt: [
                'profile' => 'm1-mvp',
                'mode' => 'full',
                'passed' => true,
                'discovered_test_files' => 390,
            ],
            secretKey: $keyPair['secret_key'],
            keyId: $keyPair['keyid'],
        );

        self::assertFileExists($bundle['capabilities_lock_path']);
        self::assertFileExists($bundle['receipt_dsse_path']);

        /** @var array<string, mixed> $lock */
        $lock = json_decode((string) file_get_contents($bundle['capabilities_lock_path']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('flexcrm.capabilities-lock.v1', $lock['schema_version']);
        self::assertSame(1, $lock['tier_summary']['verified_in_live_env']);
        self::assertSame(1, $lock['tier_summary']['bound_live']);
        self::assertSame(1, $lock['tier_summary']['contract_locked']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $lock['lock_jcs_sha256']);

        /** @var array<string, mixed> $envelope */
        $envelope = json_decode((string) file_get_contents($bundle['receipt_dsse_path']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(EvidenceAttestor::DSSE_PAYLOAD_TYPE, $envelope['payloadType']);

        $verifiedStatement = $this->attestor->verifyDsseEnvelope($envelope, $keyPair['public_key'], $keyPair['keyid']);
        self::assertSame(EvidenceAttestor::INTOTO_STATEMENT_TYPE, $verifiedStatement['_type']);
        self::assertSame(EvidenceAttestor::PREDICATE_TYPE, $verifiedStatement['predicateType']);
        self::assertSame($candidateSha, $verifiedStatement['predicate']['candidate_sha']);
        self::assertSame($bundle['capabilities_sha256'], $verifiedStatement['predicate']['capabilities_lock_sha256']);

        // Confirm exact DSSE v1.0 PAE encoding format
        $payloadBytes = (string) base64_decode((string) $envelope['payload'], strict: true);
        $expectedPae = sprintf(
            'DSSEv1 %d %s %d %s',
            strlen(EvidenceAttestor::DSSE_PAYLOAD_TYPE),
            EvidenceAttestor::DSSE_PAYLOAD_TYPE,
            strlen($payloadBytes),
            $payloadBytes,
        );
        self::assertSame($expectedPae, EvidenceAttestor::dssePae(EvidenceAttestor::DSSE_PAYLOAD_TYPE, $payloadBytes));
    }

    public function test_negative_single_byte_tamper_in_payload_breaks_ed25519_verification(): void
    {
        $keyPair = $this->attestor->generateKeyPair();
        $envelope = $this->attestor->signInTotoStatement(
            subjects: [['name' => 'gate.json', 'digest' => ['sha256' => str_repeat('b', 64)]]],
            predicate: ['passed' => true, 'steps' => 12],
            secretKey: $keyPair['secret_key'],
            keyId: $keyPair['keyid'],
        );

        // Sanity check: unmodified envelope verifies
        $verified = $this->attestor->verifyDsseEnvelope($envelope, $keyPair['public_key'], $keyPair['keyid']);
        self::assertTrue($verified['predicate']['passed']);

        // Flip 1 byte in decoded payload and re-encode base64
        $rawPayload = (string) base64_decode($envelope['payload'], strict: true);
        $tampered = $rawPayload;
        $tampered[strlen($tampered) - 2] = $tampered[strlen($tampered) - 2] === '2' ? '3' : '2';
        $tamperedEnvelope = $envelope;
        $tamperedEnvelope['payload'] = base64_encode($tampered);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ed25519 signature verification failed');
        $_ = $this->attestor->verifyDsseEnvelope($tamperedEnvelope, $keyPair['public_key'], $keyPair['keyid']);
    }

    public function test_negative_wrong_public_key_is_rejected(): void
    {
        $signer = $this->attestor->generateKeyPair();
        $other = $this->attestor->generateKeyPair();

        $envelope = $this->attestor->signInTotoStatement(
            subjects: [['name' => 'gate.json', 'digest' => ['sha256' => str_repeat('c', 64)]]],
            predicate: ['passed' => true],
            secretKey: $signer['secret_key'],
            keyId: $signer['keyid'],
        );

        $this->expectException(RuntimeException::class);
        $_ = $this->attestor->verifyDsseEnvelope($envelope, $other['public_key']);
    }
}
