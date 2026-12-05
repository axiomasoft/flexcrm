<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\DocumentVault\Application\Actions\BindBlobPointerAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\BindBlobPointerInput;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\HandleTusUploadController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\StreamVaultFileController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ZeroTxStreamAndS04UploadTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string OTHER_USER_ID = '01950000-0000-7000-8000-000000000099';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000005';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000006';

    protected function setUp(): void
    {
        parent::setUp();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function testSinglePass4MiBStreamingEncryptsBoundedMemoryAndDecryptsViaStreamController(): void
    {
        $conn = new S04TestConnection();
        $cipher = new SegmentedSecretStreamCipher();
        $repo = new S04UnitVaultRepo();

        // 4 MiB + 128 KiB payload to verify multi-segment O(4 MiB) streaming
        $plaintext = random_bytes(SegmentedSecretStreamCipher::SEGMENT_BYTES + 131_072);
        $expectedSha = hash('sha256', $plaintext);
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, $plaintext);
        rewind($source);

        $clamFrames = [];
        $s3CipherChunks = [];
        $capturedS3Headers = [];
        $txLevelsDuringIo = [];

        $conn->beginTransaction();
        $conn->commit();
        IdleTxGuard::assertZeroTransactions($conn);

        $result = $cipher->streamSinglePass4MiB(
            sourceStream: $source,
            identity: self::ACCOUNT_ID.':'.self::COMPANY_ID.':'.self::NODE_ID,
            storageKey: 'blobs/test-object.enc',
            clamAvTransport: static function (string $frameBytes, bool $isFinal) use (&$clamFrames, $conn, &$txLevelsDuringIo): ?string {
                $txLevelsDuringIo[] = $conn->transactionLevel();
                self::assertLessThanOrEqual(SegmentedSecretStreamCipher::SEGMENT_BYTES + 65_536, strlen($frameBytes));
                $clamFrames[] = $frameBytes;

                return $isFinal ? "stream: OK\0" : null;
            },
            s3ConditionalWriter: static function (string $key, Closure $nextCipherChunk, array $headers) use (&$s3CipherChunks, &$capturedS3Headers, $conn, &$txLevelsDuringIo): array {
                $txLevelsDuringIo[] = $conn->transactionLevel();
                $capturedS3Headers = $headers;
                while (($chunk = $nextCipherChunk()) !== null) {
                    self::assertLessThanOrEqual(SegmentedSecretStreamCipher::SEGMENT_BYTES + 128, strlen($chunk));
                    $s3CipherChunks[] = $chunk;
                }

                return ['etag' => '"etag-v1"', 'key' => $key];
            },
            beforeChunkIo: static fn () => IdleTxGuard::assertZeroTransactions($conn),
            expectedSha256: $expectedSha,
        );
        fclose($source);

        $storedCiphertext = implode('', $s3CipherChunks);
        $capturedClamPayload = implode('', $clamFrames);

        self::assertSame([0, 0, 0, 0], $txLevelsDuringIo);
        self::assertSame(0, $conn->transactionLevel());
        self::assertSame(2, $result['chunks_processed']);
        self::assertSame($expectedSha, $result['sha256_plain']);
        self::assertSame(strlen($plaintext), $result['plaintext_bytes']);
        self::assertSame('*', $capturedS3Headers['If-None-Match'] ?? null);
        self::assertStringStartsWith("zINSTREAM\0", $capturedClamPayload);
        self::assertStringEndsWith(pack('N', 0), $capturedClamPayload);
        self::assertStringStartsWith(SegmentedSecretStreamCipher::HEADER_MAGIC, $storedCiphertext);
        self::assertNotSame($plaintext, $storedCiphertext);

        // Decrypt via StreamVaultFileController and verify security headers
        $repo->drives[self::DRIVE_ID] = [
            'id' => self::DRIVE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
        ];
        $repo->nodes[self::NODE_ID] = [
            'id' => self::NODE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'name' => 'contract.pdf',
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
            'crypto_identity' => self::ACCOUNT_ID.':'.self::COMPANY_ID.':'.self::NODE_ID,
            'dek_wrapped' => (string) $result['dek_wrapped'],
            'storage_key' => 'blobs/test-object.enc',
            'mime_type' => 'application/pdf',
        ];

        $controller = new StreamVaultFileController($repo, $repo, $cipher, new FlexCrmDrivePermissionGuard());
        $request = $this->makeAuthorizedRequest('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET');

        $response = $controller->download(
            request: $request,
            nodeId: self::NODE_ID,
            dekUnwrapper: static fn (string $wrapped): string => (string) base64_decode($wrapped, true),
            s3Reader: static function (string $key) use ($storedCiphertext) {
                self::assertSame('blobs/test-object.enc', $key);
                $r = fopen('php://temp', 'w+b');
                self::assertIsResource($r);
                fwrite($r, $storedCiphertext);
                rewind($r);

                return $r;
            },
        );

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));

        ob_start();
        $response->sendContent();
        $downloaded = (string) ob_get_clean();
        self::assertSame($plaintext, $downloaded);
    }

    public function testTusMultiPatchHeadAndPatchFlowRejectsOverflowAndFinalizesOnlyAtByteSize(): void
    {
        $repo = new S04UnitVaultRepo();
        $cipher = new SegmentedSecretStreamCipher();
        $controller = new HandleTusUploadController($repo, $cipher);

        $chunk1 = random_bytes(SegmentedSecretStreamCipher::SEGMENT_BYTES);
        $chunk2 = random_bytes(131_072);
        $fullBytes = $chunk1.$chunk2;
        $fullSha = hash('sha256', $fullBytes);
        $totalSize = strlen($fullBytes);

        $session = $repo->createSession(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            driveId: self::DRIVE_ID,
            parentId: null,
            name: 'archive.bin',
            byteSize: $totalSize,
            mimeType: 'application/octet-stream',
            expectedSha256: $fullSha,
            callerService: 'crm',
            clientUploadKey: 'k-multi-patch',
            actorUserId: self::USER_ID,
        );
        $token = (string) $session['upload_token'];

        // 1. HEAD initial offset == 0
        $head1 = $controller->head($this->makeAuthorizedRequest('/api/v1/files/tus/'.$token, 'HEAD', headers: [
            'Tus-Resumable' => '1.0.0',
        ]), $token);
        self::assertSame(200, $head1->getStatusCode());
        self::assertSame('0', $head1->headers->get('Upload-Offset'));
        self::assertSame((string) $totalSize, $head1->headers->get('Upload-Length'));

        // 2. PATCH #1 (4 MiB < byte_size): advances offset, does NOT run final sha256 or markScanCompleted('clean')
        $s3Parts = [];
        $patch1Req = $this->makeAuthorizedRequest(
            '/api/v1/files/tus/'.$token,
            'PATCH',
            body: $chunk1,
            headers: [
                'Tus-Resumable' => '1.0.0',
                'Content-Type' => 'application/offset+octet-stream',
                'Upload-Offset' => '0',
                'Content-Length' => (string) strlen($chunk1),
            ],
        );
        $patch1Resp = $controller->patch(
            request: $patch1Req,
            uploadToken: $token,
            clamAvTransport: static fn (string $frame, bool $isFinal): ?string => $isFinal ? "stream: OK\0" : null,
            s3ConditionalWriter: static function (string $key, Closure $nextChunk, array $headers) use (&$s3Parts): array {
                $buf = '';
                while (($part = $nextChunk()) !== null) {
                    $buf .= $part;
                }
                $s3Parts[$key] = ['headers' => $headers, 'cipher' => $buf];

                return ['etag' => '"part-1"'];
            },
        );
        self::assertSame(204, $patch1Resp->getStatusCode());
        self::assertSame((string) strlen($chunk1), $patch1Resp->headers->get('Upload-Offset'));
        self::assertSame('pending', $repo->sessions[$token]['scan_status']);
        self::assertSame(0, $repo->scanCompletedCalls);

        // 3. HEAD mid-upload reports updated Upload-Offset
        $head2 = $controller->head($this->makeAuthorizedRequest('/api/v1/files/tus/'.$token, 'HEAD', headers: [
            'Tus-Resumable' => '1.0.0',
        ]), $token);
        self::assertSame((string) strlen($chunk1), $head2->headers->get('Upload-Offset'));

        // 4. Negative: oversized chunk exceeding byte_size fails with 413 payload_too_large BEFORE ClamAV or S3 I/O
        $oversizeReq = $this->makeAuthorizedRequest(
            '/api/v1/files/tus/'.$token,
            'PATCH',
            body: $chunk2.'EXTRA_BYTE',
            headers: [
                'Tus-Resumable' => '1.0.0',
                'Content-Type' => 'application/offset+octet-stream',
                'Upload-Offset' => (string) strlen($chunk1),
            ],
        );
        $clamCalledOnOverflow = false;
        $s3ChunksOnOverflow = [];
        try {
            $controller->patch(
                $oversizeReq,
                $token,
                static function (string $frame, bool $isFinal) use (&$clamCalledOnOverflow): ?string {
                    $clamCalledOnOverflow = true;

                    return $isFinal ? "stream: OK\0" : null;
                },
                static function (string $key, Closure $nextChunk) use (&$s3ChunksOnOverflow): array {
                    while (($part = $nextChunk()) !== null) {
                        $s3ChunksOnOverflow[] = $part;
                    }

                    return [];
                },
            );
            self::fail('Expected 413 payload_too_large when chunk exceeds byte_size.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.payload_too_large', $problem->errorCode);
            self::assertSame(413, $problem->httpStatus());
            self::assertFalse($clamCalledOnOverflow, 'ClamAV must not receive bytes from an overflowing PATCH chunk.');
            self::assertSame([], $s3ChunksOnOverflow, 'S3 must not receive ciphertext from an overflowing PATCH chunk.');
        }

        // 5. PATCH #2 (remaining 131072 bytes): verifies full SHA-256 and marks scan_status = 'clean'
        $patch2Req = $this->makeAuthorizedRequest(
            '/api/v1/files/tus/'.$token,
            'PATCH',
            body: $chunk2,
            headers: [
                'Tus-Resumable' => '1.0.0',
                'Content-Type' => 'application/offset+octet-stream',
                'Upload-Offset' => (string) strlen($chunk1),
                'Content-Length' => (string) strlen($chunk2),
            ],
        );
        $patch2Resp = $controller->patch(
            request: $patch2Req,
            uploadToken: $token,
            clamAvTransport: static fn (string $frame, bool $isFinal): ?string => $isFinal ? "stream: OK\0" : null,
            s3ConditionalWriter: static function (string $key, Closure $nextChunk, array $headers) use (&$s3Parts): array {
                $buf = '';
                while (($part = $nextChunk()) !== null) {
                    $buf .= $part;
                }
                $s3Parts[$key] = ['headers' => $headers, 'cipher' => $buf];

                return ['etag' => '"part-2"'];
            },
        );
        self::assertSame(204, $patch2Resp->getStatusCode());
        self::assertSame((string) $totalSize, $patch2Resp->headers->get('Upload-Offset'));
        self::assertSame('clean', $repo->sessions[$token]['scan_status']);
        self::assertSame($fullSha, $repo->sessions[$token]['sha256_plain']);
        self::assertNotEmpty($repo->sessions[$token]['dek_wrapped'] ?? null);
        self::assertSame(1, $repo->scanCompletedCalls);
        self::assertCount(2, $s3Parts);
        foreach ($s3Parts as $part) {
            self::assertSame('*', $part['headers']['If-None-Match'] ?? null);
        }

        // 6. Round-trip multi-PATCH upload -> StreamVaultFileController download decryption assertion
        $repo->drives[self::DRIVE_ID] = [
            'id' => self::DRIVE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
        ];
        $repo->nodes[self::NODE_ID] = [
            'id' => self::NODE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'name' => 'archive.bin',
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
            'crypto_identity' => (string) $repo->sessions[$token]['crypto_identity'],
            'dek_wrapped' => (string) $repo->sessions[$token]['dek_wrapped'],
            'storage_key' => (string) $repo->sessions[$token]['storage_key'],
            'mime_type' => 'application/octet-stream',
        ];

        $downloadController = new StreamVaultFileController($repo, $repo, $cipher, new FlexCrmDrivePermissionGuard());
        $downloadResp = $downloadController->download(
            request: $this->makeAuthorizedRequest('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET'),
            nodeId: self::NODE_ID,
            dekUnwrapper: static fn (string $wrapped): string => (string) base64_decode($wrapped, true),
            s3Reader: static function (string $key) use ($s3Parts) {
                self::assertArrayHasKey($key, $s3Parts);
                $r = fopen('php://temp', 'w+b');
                self::assertIsResource($r);
                fwrite($r, $s3Parts[$key]['cipher']);
                rewind($r);

                return $r;
            },
        );
        self::assertInstanceOf(StreamedResponse::class, $downloadResp);
        ob_start();
        $downloadResp->sendContent();
        $downloaded = (string) ob_get_clean();
        self::assertSame($fullBytes, $downloaded);
    }

    public function testStreamPipelineFailsClosedInsideOpenDbTransactionBeforeClamAvOrS3(): void
    {
        $conn = new S04TestConnection();
        $conn->beginTransaction();
        $cipher = new SegmentedSecretStreamCipher();

        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, 'secret');
        rewind($source);

        $clamCalled = false;
        $s3Called = false;

        try {
            $_ = $cipher->streamSinglePass4MiB(
                sourceStream: $source,
                identity: 'id',
                storageKey: 'blobs/k.enc',
                clamAvTransport: static function () use (&$clamCalled): string {
                    $clamCalled = true;

                    return "stream: OK\0";
                },
                s3ConditionalWriter: static function () use (&$s3Called): array {
                    $s3Called = true;

                    return [];
                },
                beforeChunkIo: static fn () => IdleTxGuard::assertZeroTransactions($conn),
            );
            self::fail('Expected S04 IdleTxGuard failure when DB transaction is open.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.transaction_active_during_io', $problem->errorCode);
            self::assertSame(503, $problem->httpStatus());
            self::assertFalse($clamCalled, 'ClamAV must never be called inside an open DB transaction.');
            self::assertFalse($s3Called, 'S3 must never be called inside an open DB transaction.');
        } finally {
            fclose($source);
            $conn->rollBack();
        }
    }

    public function testPersonalDriveIsolationEnforcesExactReferrerAndFrozenCustodianReadOnly(): void
    {
        $repo = new S04UnitVaultRepo();
        $cipher = new SegmentedSecretStreamCipher();
        $guard = new FlexCrmDrivePermissionGuard();
        $controller = new StreamVaultFileController($repo, $repo, $cipher, $guard);

        $repo->drives[self::DRIVE_ID] = [
            'id' => self::DRIVE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'owner_user_id' => self::USER_ID,
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_PERSONAL,
        ];
        $repo->nodes[self::NODE_ID] = [
            'id' => self::NODE_ID,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'owner_user_id' => self::USER_ID,
            'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_PERSONAL,
            'dek_wrapped' => base64_encode(random_bytes(32)),
            'storage_key' => 'blobs/p.enc',
            'mime_type' => 'application/pdf',
        ];

        // 1. Direct CRM referrer and non-exact prefix org.user.extra are both rejected
        foreach (['crm.deal', 'org.user.extra'] as $referrer) {
            $req = $this->makeAuthorizedRequest('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET', headers: [
                'FlexCrm-Referrer-Entity-Type' => $referrer,
            ]);
            try {
                $controller->download($req, self::NODE_ID, static fn (string $w): string => (string) base64_decode($w, true), static fn () => throw new RuntimeException('S3 must not be touched.'));
                self::fail('Expected PersonalDrive reference '.$referrer.' to be rejected.');
            } catch (DomainProblem $problem) {
                self::assertSame('files.access_denied', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }
        }

        // 2. Another user with addon:compliance_archive CANNOT read or write an active employee's PersonalDrive
        $complianceCtx = $this->makeContext(self::OTHER_USER_ID, ['plan:base', 'addon:compliance_archive']);
        try {
            $guard->assertPersonalDriveIsolation($repo->drives[self::DRIVE_ID], $complianceCtx);
            self::fail('Active PersonalDrive must not be readable by another user even with addon:compliance_archive.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.access_denied', $problem->errorCode);
        }

        // 3. Frozen/offboarded PersonalDrive allows explicit custodian read, NEVER non-owner writes (including BindBlobPointerAction)
        $frozenDrive = $repo->drives[self::DRIVE_ID] + ['frozen' => true, 'custodian_read' => true];
        $repo->drives[self::DRIVE_ID] = $frozenDrive;
        $guard->assertPersonalDriveIsolation($frozenDrive, $complianceCtx, custodianRead: true, isWrite: false);
        try {
            $guard->assertCanWriteDrive($frozenDrive, $complianceCtx);
            self::fail('Non-owner custodian must never write to PersonalDrive.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.access_denied', $problem->errorCode);
        }

        $sess = $repo->createSession(self::ACCOUNT_ID, self::COMPANY_ID, self::DRIVE_ID, null, 'custodian.pdf', 64, 'application/pdf', str_repeat('a', 64), 'files', 'k-custodian', self::OTHER_USER_ID);
        $repo->markScanCompleted(self::ACCOUNT_ID, self::COMPANY_ID, (string) $sess['upload_id'], 'clean', str_repeat('a', 64), (string) $sess['upload_id'], 'blobs/cust.enc');
        $bindAction = new BindBlobPointerAction($repo, $repo, $guard);
        try {
            $_ = $bindAction->execute(
                new BindBlobPointerInput((string) $sess['upload_id'], self::NODE_ID, '01950000-0000-7000-8000-000000000077', 'files', 'org.user', self::USER_ID, str_repeat('a', 64)),
                $complianceCtx,
            );
            self::fail('Non-owner custodian must never write via BindBlobPointerAction on frozen PersonalDrive.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.access_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function testClamAvInfectedAndUnavailableFailClosedBeforeCommit(): void
    {
        $conn = new S04TestConnection();
        $cipher = new SegmentedSecretStreamCipher();

        foreach ([
            ['reply' => "stream: Eicar-Signature FOUND\0", 'code' => 'files.blob_infected', 'status' => 422],
            ['reply' => "ERROR\0", 'code' => 'files.malware_scan_unavailable', 'status' => 503],
        ] as $case) {
            $source = fopen('php://temp', 'w+b');
            self::assertIsResource($source);
            fwrite($source, 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*');
            rewind($source);

            try {
                $_ = $cipher->streamSinglePass4MiB(
                    sourceStream: $source,
                    identity: 'id',
                    storageKey: 'blobs/eicar.enc',
                    clamAvTransport: static fn (string $f, bool $isFinal): ?string => $isFinal ? $case['reply'] : null,
                    s3ConditionalWriter: static function (string $k, Closure $nextChunk): array {
                        while ($nextChunk() !== null) {
                        }

                        return [];
                    },
                    beforeChunkIo: static fn () => IdleTxGuard::assertZeroTransactions($conn),
                );
                self::fail('Expected ClamAV failure to abort upload.');
            } catch (DomainProblem $problem) {
                self::assertSame($case['code'], $problem->errorCode);
                self::assertSame($case['status'], $problem->httpStatus());
            } finally {
                fclose($source);
            }
        }
    }

    public function testEnforceAppSeatAndEnsureScopeContextFailClosedWhenAttributesAbsent(): void
    {
        $emptyReq = Request::create('/api/v1/files/tus/'.self::NODE_ID, 'HEAD');
        try {
            EnforceAppSeat::assertAuthorized($emptyReq);
            self::fail('Expected EnforceAppSeat to fail closed when seat attribute is null.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.app_seat_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $seatWithoutSlots = Request::create('/api/v1/files/tus/'.self::NODE_ID, 'HEAD');
        $seatWithoutSlots->attributes->set(EnforceAppSeat::ATTR_SEAT_ACTIVE, true);
        try {
            EnforceAppSeat::assertAuthorized($seatWithoutSlots);
            self::fail('Expected EnforceAppSeat to fail closed when licensed slots are missing.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.entitlement_required', $problem->errorCode);
            self::assertSame(402, $problem->httpStatus());
        }

        $systemScopeReq = Request::create('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET');
        $systemScopeReq->attributes->set(ScopeContext::class, new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: 'inc-1',
            scopeId: null,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: self::USER_ID,
            activeRoleId: self::ROLE_ID,
            searchPath: SchemaSearchPath::from(['files', 'ext', 'pg_temp']),
            scopeGucNoun: 'company',
        ));
        try {
            $_ = EnsureScopeContext::toOperationContext($systemScopeReq);
            self::fail('Expected EnsureScopeContext to fail closed for null scopeId / system scope.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.scope_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function testLegacyFilesVaultRoutesDoNotExist(): void
    {
        $legacyRouteFile = dirname(__DIR__, 5).'/apps/files/routes/FilesVaultRoutes.php';
        self::assertFileDoesNotExist($legacyRouteFile);
    }

    /**
     * @param array<string, string> $headers
     */
    private function makeAuthorizedRequest(
        string $uri,
        string $method,
        string $body = '',
        array $headers = [],
    ): Request {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $server[$key] = $value;
            } else {
                $server['HTTP_'.$key] = $value;
            }
        }

        $request = Request::create($uri, $method, server: $server, content: $body);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: 'inc-1',
            scopeId: self::COMPANY_ID,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::COMPANY_ID],
            actorId: self::USER_ID,
            activeRoleId: self::ROLE_ID,
            searchPath: SchemaSearchPath::from(['files', 'ext', 'pg_temp']),
            scopeGucNoun: 'company',
        );
        $actor = new S04TestActor(self::USER_ID);
        $request->attributes->set(ScopeContext::class, $scope);
        $request->attributes->set(EnforceAppSeat::ATTR_SEAT_ACTIVE, true);
        $request->attributes->set(EnforceAppSeat::ATTR_LICENSED_SLOTS, ['plan:base', 'addon:storage']);
        $request->setUserResolver(static fn () => $actor);

        return $request;
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(string $actorId = self::USER_ID, array $slots = ['plan:base', 'addon:storage']): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000010'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: (int) hrtime(true) + 10_000_000_000,
            channel: 'rest',
        );
    }
}

final readonly class S04TestActor implements Authorizable, Authenticatable
{
    public function __construct(private string $id) {}

    public function can($abilities, $arguments = []): bool
    {
        return true;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}

final class S04UnitVaultRepo implements DriveRepository, NodeRepository, UploadSessionRepository
{
    /** @var array<string, array<string, mixed>> */
    public array $drives = [];

    /** @var array<string, array<string, mixed>> */
    public array $nodes = [];

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    public int $scanCompletedCalls = 0;

    public function findById(string $accountId, string $companyId, string $id): ?array
    {
        return $this->nodes[$id] ?? $this->drives[$id] ?? $this->sessions[$id] ?? null;
    }

    public function findByEntity(string $accountId, string $companyId, string $entityType, string $entityId): ?array
    {
        return null;
    }

    public function ensureEntityDrive(
        string $accountId,
        string $companyId,
        string $profileCode,
        string $entityType,
        string $entityId,
        string $deterministicDriveId,
        string $rootFolderId,
        array $seedFolders = [],
        array $principalUrns = [],
        int $aclSeq = 1,
    ): array {
        return [];
    }

    public function markFrozenOnOffboard(string $accountId, string $companyId, string $userId): void {}

    public function archiveEntityDrive(string $accountId, string $companyId, string $entityType, string $entityId): void {}

    public function transferEntityCompany(string $accountId, string $fromCompanyId, string $toCompanyId, string $entityType, string $entityId): void {}

    public function findManyByIds(string $accountId, string $companyId, array $nodeIds): array
    {
        return [];
    }

    public function listChildren(string $accountId, string $companyId, string $driveId, ?string $folderId, ?string $afterId, int $limit): array
    {
        return ['items' => [], 'next_cursor' => null];
    }

    public function search(string $accountId, string $companyId, ?string $driveId, string $query, ?string $afterId, int $limit): array
    {
        return ['items' => [], 'next_cursor' => null];
    }

    public function createFolder(string $accountId, string $companyId, string $driveId, ?string $parentId, string $name, string $createdByUserId, ?string $nodeId = null): array
    {
        return [];
    }

    public function copyCowNode(string $accountId, string $companyId, string $sourceNodeId, string $targetDriveId, ?string $targetParentId, string $actorUserId, ?string $newName = null, ?string $idempotencyKey = null, ?string $jcsDigest = null): array
    {
        return [];
    }

    public function moveNode(string $accountId, string $companyId, string $nodeId, string $targetDriveId, ?string $targetParentId, ?string $newName = null): array
    {
        return [];
    }

    public function detachPointers(string $accountId, string $companyId, string $ownerCell, string $ownerEntityId, array $pointerIds): array
    {
        return [];
    }

    public function updateGrant(string $accountId, string $companyId, string $nodeId, string $subjectKind, string $subjectId, string $grantRole, ?string $externalShareTtlIso = null): array
    {
        return [];
    }

    public function hasActiveLegalHold(string $accountId, string $companyId, string $nodeId): bool
    {
        return false;
    }

    public function checkExistsBatch(string $accountId, string $companyId, array $nodeIds): array
    {
        return [];
    }

    public function createSession(
        string $accountId,
        string $companyId,
        string $driveId,
        ?string $parentId,
        string $name,
        int $byteSize,
        string $mimeType,
        ?string $expectedSha256,
        string $callerService,
        string $clientUploadKey,
        string $actorUserId,
        int $chunkSizeBytes = 4_194_304,
        ?string $jcsDigest = null,
        int $ttlSeconds = 7_200,
    ): array {
        $id = '01950000-0000-7000-8000-000000000801';
        $record = [
            'upload_id' => $id,
            'upload_token' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'drive_id' => $driveId,
            'byte_size' => $byteSize,
            'received_bytes' => 0,
            'expected_sha256' => $expectedSha256,
            'caller_service' => $callerService,
            'scan_status' => 'pending',
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSeconds),
        ];
        $this->sessions[$id] = $record;

        return $record;
    }

    public function findByToken(string $accountId, string $companyId, string $uploadToken): ?array
    {
        return $this->sessions[$uploadToken] ?? null;
    }

    public function advanceOffset(
        string $accountId,
        string $companyId,
        string $uploadId,
        int $expectedOffset,
        int $nextOffset,
        ?string $hashState = null,
        ?string $dekWrappedB64 = null,
        ?string $partStorageKey = null,
    ): void {
        $this->sessions[$uploadId]['received_bytes'] = $nextOffset;
        $this->sessions[$uploadId]['hash_state'] = $hashState;
        if ($dekWrappedB64 !== null) {
            $this->sessions[$uploadId]['dek_wrapped'] = $dekWrappedB64;
        }
        if ($partStorageKey !== null) {
            $this->sessions[$uploadId]['part_storage_keys'] ??= [];
            $this->sessions[$uploadId]['part_storage_keys'][] = $partStorageKey;
            $this->sessions[$uploadId]['part_storage_entries'] ??= [];
            $this->sessions[$uploadId]['part_storage_entries'][] = ['key' => $partStorageKey, 'offset' => $expectedOffset];
        }
    }

    public function markScanCompleted(
        string $accountId,
        string $companyId,
        string $uploadId,
        string $scanStatus,
        string $sha256Plain,
        string $blobId,
        string $storageKey,
        ?string $dekWrappedB64 = null,
        ?string $keyId = null,
        ?string $cryptoIdentity = null,
    ): array {
        ++$this->scanCompletedCalls;
        $this->sessions[$uploadId]['scan_status'] = $scanStatus;
        $this->sessions[$uploadId]['sha256_plain'] = $sha256Plain;
        $this->sessions[$uploadId]['blob_id'] = $blobId;
        $this->sessions[$uploadId]['storage_key'] = $storageKey;
        if ($dekWrappedB64 !== null) {
            $this->sessions[$uploadId]['dek_wrapped'] = $dekWrappedB64;
        }
        if ($cryptoIdentity !== null) {
            $this->sessions[$uploadId]['crypto_identity'] = $cryptoIdentity;
        }

        return $this->sessions[$uploadId];
    }

    public function bindPointer(string $accountId, string $companyId, string $uploadId, string $nodeId, string $revisionId, string $ownerCell, string $ownerEntityType, string $ownerEntityId, ?string $expectedSha256 = null, ?string $idempotencyKey = null, ?string $jcsDigest = null): array
    {
        return [];
    }
}

final class S04TestConnection implements ConnectionInterface
{
    public int $level = 0;

    public function table($table, $as = null)
    {
        throw new RuntimeException('Not supported.');
    }

    public function raw($value)
    {
        throw new RuntimeException('Not supported.');
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return null;
    }

    public function scalar($query, $bindings = [], $useReadPdo = true)
    {
        return null;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        yield from [];
    }

    public function insert($query, $bindings = [])
    {
        return true;
    }

    public function update($query, $bindings = [])
    {
        return 0;
    }

    public function delete($query, $bindings = [])
    {
        return 0;
    }

    public function statement($query, $bindings = [])
    {
        return true;
    }

    public function affectingStatement($query, $bindings = [])
    {
        return 0;
    }

    public function unprepared($query)
    {
        return true;
    }

    public function prepareBindings(array $bindings)
    {
        return $bindings;
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        $this->beginTransaction();
        try {
            $res = $callback($this);
            $this->commit();

            return $res;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        ++$this->level;
    }

    public function commit(): void
    {
        $this->level = max(0, $this->level - 1);
    }

    public function rollBack(): void
    {
        $this->level = max(0, $this->level - 1);
    }

    public function transactionLevel(): int
    {
        return $this->level;
    }

    public function pretend(Closure $callback)
    {
        return [];
    }

    public function getDatabaseName(): string
    {
        return 'acc_test';
    }
}
