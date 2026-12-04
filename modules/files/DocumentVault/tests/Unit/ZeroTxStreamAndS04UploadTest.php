<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Unit;

use App\Http\Streaming\NodeStreamDownloadController;
use App\Http\Streaming\VerifyTusUploadTokenMiddleware;
use App\Http\Streaming\ZeroTxStream;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;

$repoRoot = dirname(__DIR__, 5);
if (! class_exists(ZeroTxStream::class)) {
    require_once $repoRoot.'/apps/files/app/Http/Streaming/ZeroTxStream.php';
    require_once $repoRoot.'/apps/files/app/Http/Streaming/VerifyTusUploadTokenMiddleware.php';
    require_once $repoRoot.'/apps/files/app/Http/Streaming/NodeStreamDownloadController.php';
}

final class ZeroTxStreamAndS04UploadTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string OTHER_USER_ID = '01950000-0000-7000-8000-000000000099';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000005';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000006';

    public function testTusMultiChunk4MiBUploadEncryptsWithXChaCha20SendsIfNoneMatchAndDecryptsOnDownload(): void
    {
        $conn = new S04TestConnection();
        $cipher = new SegmentedSecretStreamCipher();
        $stream = new ZeroTxStream($cipher);

        // 4 MiB + 128 KiB payload to verify multi-segment streaming
        $plaintext = random_bytes(ZeroTxStream::CHUNK_BYTES + 131_072);
        $expectedSha = hash('sha256', $plaintext);
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, $plaintext);
        rewind($source);

        $capturedClamPayload = '';
        $capturedS3Headers = [];
        $storedCiphertext = '';
        $txLevelsDuringIo = [];

        $result = $stream->upload(
            sourceStream: $source,
            identity: self::ACCOUNT_ID.':'.self::COMPANY_ID.':'.self::NODE_ID,
            db: $conn,
            phaseAReadMeta: static function () use ($conn): array {
                $conn->beginTransaction();
                // Phase A meta-TX must close before Phase B
                $conn->commit();

                return ['storage_key' => 'blobs/test-object.enc'];
            },
            clamAvTransport: static function (string $payload) use (&$capturedClamPayload, $conn, &$txLevelsDuringIo): string {
                $txLevelsDuringIo[] = $conn->transactionLevel();
                $capturedClamPayload = $payload;

                return "stream: OK\0";
            },
            s3ConditionalWriter: static function (string $key, mixed $cipherResource, array $headers) use (&$storedCiphertext, &$capturedS3Headers, $conn, &$txLevelsDuringIo): array {
                $txLevelsDuringIo[] = $conn->transactionLevel();
                $capturedS3Headers = $headers;
                $storedCiphertext = (string) stream_get_contents($cipherResource);

                return ['etag' => '"etag-v1"', 'key' => $key];
            },
            phaseDCommitMeta: static function (array $completed) use ($conn): array {
                $conn->beginTransaction();
                $conn->commit();

                return $completed;
            },
            expectedSha256: $expectedSha,
        );
        fclose($source);

        self::assertSame([0, 0], $txLevelsDuringIo);
        self::assertSame(0, $conn->transactionLevel());
        self::assertSame(2, $result['chunks_processed']);
        self::assertSame($expectedSha, $result['sha256_plain']);
        self::assertSame(strlen($plaintext), $result['plaintext_bytes']);
        self::assertSame('*', $capturedS3Headers['If-None-Match'] ?? null);
        self::assertStringStartsWith("zINSTREAM\0", $capturedClamPayload);
        self::assertStringEndsWith(pack('N', 0), $capturedClamPayload);
        self::assertStringStartsWith(SegmentedSecretStreamCipher::HEADER_MAGIC, $storedCiphertext);
        self::assertNotSame($plaintext, $storedCiphertext);

        // Verify decryption via NodeStreamDownloadController
        $controller = new NodeStreamDownloadController($stream, new FlexCrmDrivePermissionGuard());
        $request = Request::create('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET');
        $dek = base64_decode((string) $result['dek_wrapped'], true);
        self::assertIsString($dek);

        $response = $controller->download(
            request: $request,
            nodeId: self::NODE_ID,
            loadMeta: static fn (string $id, OperationContext $ctx): array => [
                'node' => [
                    'id' => $id,
                    'account_id' => self::ACCOUNT_ID,
                    'company_id' => self::COMPANY_ID,
                    'drive_id' => self::DRIVE_ID,
                    'name' => 'contract.pdf',
                    'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
                ],
                'drive' => [
                    'id' => self::DRIVE_ID,
                    'account_id' => self::ACCOUNT_ID,
                    'company_id' => self::COMPANY_ID,
                    'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
                ],
                'identity' => self::ACCOUNT_ID.':'.self::COMPANY_ID.':'.self::NODE_ID,
                'dek' => $dek,
                'storage_key' => 'blobs/test-object.enc',
                'mime_type' => 'application/pdf',
                'name' => 'contract.pdf',
            ],
            s3Reader: static function () use ($storedCiphertext) {
                $r = fopen('php://temp', 'w+b');
                self::assertIsResource($r);
                fwrite($r, $storedCiphertext);
                rewind($r);

                return $r;
            },
            contextOverride: $this->makeContext(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('private, no-store', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        ob_start();
        $response->sendContent();
        $downloaded = (string) ob_get_clean();

        self::assertSame($plaintext, $downloaded);
    }

    public function testZeroTxStreamFailsClosedInsideOpenDbTransactionBeforeClamAvOrS3(): void
    {
        $conn = new S04TestConnection();
        $conn->beginTransaction();

        $stream = new ZeroTxStream(new SegmentedSecretStreamCipher());
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        fwrite($source, 'payload');
        rewind($source);

        $clamCalled = false;
        $s3Called = false;

        try {
            $_ = $stream->upload(
                sourceStream: $source,
                identity: 'id-1',
                db: $conn,
                phaseAReadMeta: static fn (): array => ['storage_key' => 'blobs/x.enc'],
                clamAvTransport: static function () use (&$clamCalled): string {
                    $clamCalled = true;

                    return "stream: OK\0";
                },
                s3ConditionalWriter: static function () use (&$s3Called): array {
                    $s3Called = true;

                    return [];
                },
                phaseDCommitMeta: static fn (array $completed): array => $completed,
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

    public function testPersonalDriveDirectDownloadFromCrmOrTaskIsRejectedWith403(): void
    {
        $stream = new ZeroTxStream(new SegmentedSecretStreamCipher());
        $controller = new NodeStreamDownloadController($stream, new FlexCrmDrivePermissionGuard());

        $request = Request::create('/api/v1/files/nodes/'.self::NODE_ID.'/download', 'GET', server: [
            'HTTP_FLEXCRM_REFERRER_ENTITY_TYPE' => 'crm.deal',
        ]);

        try {
            $_ = $controller->download(
                request: $request,
                nodeId: self::NODE_ID,
                loadMeta: static fn (string $id, OperationContext $ctx): array => [
                    'node' => [
                        'id' => $id,
                        'account_id' => self::ACCOUNT_ID,
                        'company_id' => self::COMPANY_ID,
                        'drive_id' => self::DRIVE_ID,
                        'owner_user_id' => self::USER_ID,
                        'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_PERSONAL,
                    ],
                    'drive' => [
                        'id' => self::DRIVE_ID,
                        'account_id' => self::ACCOUNT_ID,
                        'company_id' => self::COMPANY_ID,
                        'owner_user_id' => self::USER_ID,
                        'drive_profile' => FlexCrmDrivePermissionGuard::PROFILE_PERSONAL,
                    ],
                    'identity' => 'id',
                    'dek' => random_bytes(32),
                    'storage_key' => 'blobs/p.enc',
                    'mime_type' => 'application/pdf',
                    'name' => 'private.pdf',
                ],
                s3Reader: static fn () => throw new RuntimeException('S3 must not be touched.'),
                contextOverride: $this->makeContext(self::USER_ID),
            );
            self::fail('Expected PersonalDrive direct CRM reference to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.access_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function testClamAvInfectedAndUnavailableFailClosedBeforeS3Write(): void
    {
        $conn = new S04TestConnection();
        $stream = new ZeroTxStream(new SegmentedSecretStreamCipher());

        foreach ([
            ['reply' => "stream: Eicar-Signature FOUND\0", 'code' => 'files.blob_infected', 'status' => 422],
            ['reply' => "ERROR\0", 'code' => 'files.malware_scan_unavailable', 'status' => 503],
        ] as $case) {
            $source = fopen('php://temp', 'w+b');
            self::assertIsResource($source);
            fwrite($source, 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*');
            rewind($source);

            $s3Written = false;
            try {
                $_ = $stream->upload(
                    sourceStream: $source,
                    identity: 'id',
                    db: $conn,
                    phaseAReadMeta: static fn (): array => ['storage_key' => 'blobs/eicar.enc'],
                    clamAvTransport: static fn (): string => $case['reply'],
                    s3ConditionalWriter: static function () use (&$s3Written): array {
                        $s3Written = true;

                        return [];
                    },
                    phaseDCommitMeta: static fn (array $c): array => $c,
                );
                self::fail('Expected ClamAV failure to abort upload.');
            } catch (DomainProblem $problem) {
                self::assertSame($case['code'], $problem->errorCode);
                self::assertSame($case['status'], $problem->httpStatus());
                self::assertFalse($s3Written, 'S3 must not receive infected or unscanned blobs.');
            } finally {
                fclose($source);
            }
        }
    }

    public function testVerifyTusUploadTokenMiddlewareRejectsInvalidTusHeaderAndAcceptsValidToken(): void
    {
        $middleware = new VerifyTusUploadTokenMiddleware(hmacSecret: 'test-secret');
        self::assertTrue($middleware->isValidToken(self::NODE_ID));
        $signedToken = 'sess1.'.hash_hmac('sha256', 'sess1', 'test-secret');
        self::assertTrue($middleware->isValidToken($signedToken));
        self::assertFalse($middleware->isValidToken('bad-token'));

        $badRequest = Request::create('/api/v1/files/tus/'.self::NODE_ID, 'PATCH');
        try {
            $middleware->handle($badRequest, static fn () => throw new RuntimeException('Should not reach next.'));
            self::fail('Expected 412 for missing Tus-Resumable header.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.unsupported_tus_version', $problem->errorCode);
            self::assertSame(412, $problem->httpStatus());
        }

        IdleTxGuard::assertZeroTransactions(new S04TestConnection());
    }

    public function testLegacyFilesVaultRoutesDoNotExist(): void
    {
        $legacyRouteFile = dirname(__DIR__, 5).'/apps/files/routes/FilesVaultRoutes.php';
        self::assertFileDoesNotExist($legacyRouteFile);
    }

    private function makeContext(string $actorId = self::USER_ID): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['plan:base', 'addon:storage'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000010'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: (int) hrtime(true) + 10_000_000_000,
            channel: 'rest',
        );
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
