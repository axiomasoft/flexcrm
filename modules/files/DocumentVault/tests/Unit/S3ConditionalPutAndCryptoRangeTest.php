<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Aws\S3\S3Client;
use Closure;
use FlexCrm\Modules\DocumentVault\Application\Gc\Actions\RewrapBlobKeysAction;
use FlexCrm\Modules\DocumentVault\Application\Recovery\Actions\VerifyRecoveryAction;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Contracts\WrappedKeyRepository;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\FlexCrmKeyManagement;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\LaravelStreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\EncryptedStreamResponse;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentVault\Application\Actions\IssueDownloadGrantAction;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Dtos\IssueDownloadGrantInput;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Configuration\VaulterOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Content\ContentDelivery;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\DriveContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionBlockedException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext as DeliveryContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\RequireVerifiedDeletionCustody;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\SignedContentUrl;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;
use Vaulter\Media\Encryption\EncryptedReadStream;
use Vaulter\Media\Encryption\InvalidEncryptedSegment;
use Vaulter\Media\Encryption\SegmentedSecretStreamCipher as SodiumSegments;

final class S3ConditionalPutAndCryptoRangeTest extends TestCase
{
    public function testSecondConditionalPutMustReturn412(): void
    {
        $requests = [];
        $this->probe(412, $requests)->verify();

        self::assertSame(['PutObject', 'PutObject', 'DeleteObject'], array_column($requests, 0));
        self::assertSame('*', $requests[0][1]['IfNoneMatch']);
        self::assertSame('*', $requests[1][1]['IfNoneMatch']);
        self::assertSame($requests[0][1]['Key'], $requests[1][1]['Key']);
        self::assertSame('probe-version', $requests[2][1]['VersionId']);
    }

    public function testConflictStatus409CannotPassTheBootProbe(): void
    {
        $requests = [];
        $this->expectException(RuntimeException::class);
        $this->probe(409, $requests)->verify();
    }

    public function testBackendThatOverwritesCannotPassTheBootProbe(): void
    {
        $requests = [];
        $this->expectException(RuntimeException::class);
        $this->probe(200, $requests)->verify();
    }

    public function testRangeCrossingSegmentBoundaryProducesExact206(): void
    {
        $segment = SegmentedSecretStreamCipher::SEGMENT_BYTES;
        $plain = str_repeat('a', $segment).str_repeat('b', $segment).str_repeat('c', 1_100_000);
        [$cipher, $encrypted, $dek] = $this->encrypt($plain);
        try {
            self::assertSame(SegmentedSecretStreamCipher::HEADER, fread($encrypted, 23));
            self::assertSame(strlen($plain) + 23 + 3 * 41, fstat($encrypted)['size']);
            $start = $segment - 17;
            $end = $segment + 13;
            $response = EncryptedStreamResponse::make("bytes={$start}-{$end}", strlen($plain), function () use ($cipher, $encrypted, $plain, $dek) {
                return EncryptedReadStream::open(strlen($plain), function (int $index) use ($cipher, $encrypted, $plain, $dek): string {
                    $record = $cipher->record($index, strlen($plain));
                    fseek($encrypted, $record['offset']);

                    return $cipher->decrypt(fread($encrypted, $record['length']), $record['plaintext'], 'blob-identity', $index, $dek);
                }, static function (): void {});
            });
            self::assertSame(206, $response->getStatusCode());
            self::assertSame("bytes {$start}-{$end}/".strlen($plain), $response->headers->get('Content-Range'));
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            ob_start();
            try {
                $response->sendContent();
                self::assertSame(substr($plain, $start, $end - $start + 1), ob_get_contents());
            } finally {
                ob_end_clean();
            }
        } finally {
            fclose($encrypted);
            sodium_memzero($dek);
        }
    }

    public function testChangingOneCiphertextByteFailsAuthentication(): void
    {
        [$cipher, $encrypted, $dek] = $this->encrypt('authenticated payload');
        try {
            fseek($encrypted, 23);
            $record = stream_get_contents($encrypted);
            $record[29] = chr(ord($record[29]) ^ 1);
            $this->expectException(InvalidEncryptedSegment::class);
            $cipher->decrypt($record, 21, 'blob-identity', 0, $dek);
        } finally {
            fclose($encrypted);
            sodium_memzero($dek);
        }
    }

    public function testDirectUrlRejectsEncryptedBlobEvenWithDirectSigningEnabled(): void
    {
        VaultDatabaseFixture::run($this, function (Application $app, Connection $db): void {
            $db->table('v_drives')->where('id', VaultDatabaseFixture::DRIVE)->update([
                'profile' => 'company',
                'owner_type' => 'org_company',
                'owner_id' => FilesTestScope::COMPANY,
            ]);
            $db->table('v_nodes')->where('id', VaultDatabaseFixture::NODE)->update(['profile' => 'company']);
            $app->make('config')->set('vaulter-drive.downloads.delivery_mode', 'direct_signed');
            $signer = $this->createMock(DirectContentUrlSigner::class);
            $signer->expects(self::once())->method('sign')->willReturnCallback(
                static fn (ImmutableContentIdentity $identity, \DateTimeImmutable $expiresAt): SignedContentUrl => new SignedContentUrl(
                    'https://storage.example/file', $expiresAt, $identity->fingerprint(), $identity->storageVersion,
                ),
            );
            $app->instance(DirectContentUrlSigner::class, $signer);
            $delivery = $app->make(ContentDelivery::class);
            $context = DeliveryContext::system(Drive::query()->findOrFail(VaultDatabaseFixture::DRIVE), 'delivery-test');
            $node = Node::query()->findOrFail(VaultDatabaseFixture::NODE);
            $revision = FileRevision::query()->findOrFail(VaultDatabaseFixture::REVISION);

            self::assertSame('https://storage.example/file', $delivery->directUrl($context, $node, $revision, 30)->url);

            $db->table('v_blobs')->where('id', VaultDatabaseFixture::BLOB)->update([
                'wrapped_dek' => 'wrapped-key-fixture',
                'encryption_key_id' => FilesTestScope::ROLE,
            ]);
            $this->expectException(ProfileRestrictionException::class);
            $this->expectExceptionMessage('[direct_content_url]');
            $delivery->directUrl($context, $node, $revision, 30);
        });
    }

    public function testInvalidRangeReturns416WithoutOpeningObject(): void
    {
        $response = EncryptedStreamResponse::make('bytes=0-5,10-12', 20, static fn () => throw new RuntimeException());
        self::assertSame(416, $response->getStatusCode());
        self::assertSame('bytes */20', $response->headers->get('Content-Range'));
    }

    public function testGrantRejects301WithoutAuthorizingOrClamping(): void
    {
        $repository = $this->createMock(DownloadRepository::class);
        $repository->expects(self::never())->method('authorize');
        $actor = (new User())->setKeyType('string')->forceFill(['id' => FilesTestScope::ACTOR]);
        $action = new IssueDownloadGrantAction(
            $this->grants(),
            $repository,
            new FilesExecutionScope(FilesTestScope::forCompany(), $actor),
        );
        $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');
        $ctx = new OperationContext(
            accountId: $zero,
            activeCompanyId: $zero,
            companyMode: 'company',
            visibleCompanyIds: [$zero->toString()],
            actorUserId: $zero,
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: $zero,
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        try {
            (void) $action->execute(new IssueDownloadGrantInput('node', 301), $ctx);
            self::fail('TTL 301 must be rejected with 422.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('files.invalid_stream_grant_ttl', $problem->errorCode);
        }
    }

    public function testGrantExpiresAndIsBoundToCurrentRole(): void
    {
        $scope = FilesTestScope::vault();
        $grants = $this->grants();
        $grant = $grants->issue($scope, 'node', 'revision', 1, 100);
        self::assertSame(['node', 'revision'], $grants->verify($scope, $grant, 100));

        try {
            $grants->verify(FilesTestScope::vault(role: FilesTestScope::OTHER_COMPANY), $grant, 100);
            self::fail('Grant must bind the active role.');
        } catch (RuntimeException) {
            $this->expectException(RuntimeException::class);
            $grants->verify($scope, $grant, 101);
        }
    }

    public function testKeyRewrapPreservesDataKeyAndAuthenticatesTampering(): void
    {
        $first = FilesTestScope::COMPANY;
        $second = FilesTestScope::OTHER_COMPANY;
        $keys = [$first => random_bytes(32), $second => random_bytes(32)];
        $dek = random_bytes(32);
        $old = new FlexCrmKeyManagement($first, $keys);
        $new = new FlexCrmKeyManagement($second, $keys);
        $original = $old->wrap($dek);
        $wrapped = $new->wrap($new->unwrap($original['key_id'], $original['wrapped_dek']));
        self::assertSame($dek, $new->unwrap($wrapped['key_id'], $wrapped['wrapped_dek']));
        self::assertSame($second, $wrapped['key_id']);
        $this->expectException(RuntimeException::class);
        $new->unwrap($first, $wrapped['wrapped_dek']);
    }

    public function testRewrapBlobKeysActionRotatesBatchAndPreservesDek(): void
    {
        $first = FilesTestScope::COMPANY;
        $second = FilesTestScope::OTHER_COMPANY;
        $keys = [$first => random_bytes(32), $second => random_bytes(32)];
        $dek = random_bytes(32);
        $encodedOld = BlobDataKey::encode((new FlexCrmKeyManagement($first, $keys))->wrap($dek)['wrapped_dek']);
        $newKms = new FlexCrmKeyManagement($second, $keys);

        $rotatedKey = null;
        $repo = new class($first, $encodedOld, $rotatedKey) implements WrappedKeyRepository {
            public function __construct(
                private string $oldKeyId,
                private string $oldWrapped,
                public ?string &$rotated,
            ) {}

            public function rewrapBatch(VaultScope $scope, string $activeKeyId, Closure $rewrap): int
            {
                $this->rotated = ($rewrap)($this->oldKeyId, $this->oldWrapped);

                return 1;
            }
        };

        $count = (new RewrapBlobKeysAction($repo, $newKms))->execute(FilesTestScope::vault());
        self::assertSame(1, $count);
        self::assertIsString($rotatedKey);
        self::assertStringStartsWith('files-v1:', $rotatedKey);
        self::assertSame($dek, $newKms->unwrap($second, BlobDataKey::decode($rotatedKey)));
    }

    public function testConfigFilesCompileCleanlyAndReject216hGcGrace(): void
    {
        $configDir = dirname(__DIR__, 5).'/apps/files/config';
        $core = VaulterOptions::fromArray(require $configDir.'/vaulter.php');
        $media = MediaOptions::fromArray(require $configDir.'/vaulter-media.php');
        $drive = DriveOptions::fromArray(require $configDir.'/vaulter-drive.php');

        self::assertSame('vaulter_s3', $media->disk);
        self::assertSame(217, $media->gcGraceHours);
        self::assertSame(217, $media->orphanGraceHours);
        self::assertSame('strict', $drive->downloads->deliveryMode);
        self::assertFalse($core->modules['webhooks']);

        $prev = getenv('VAULTER_GC_GRACE_HOURS');
        putenv('VAULTER_GC_GRACE_HOURS=216');
        try {
            $this->expectException(InvalidArgumentException::class);
            require $configDir.'/vaulter-media.php';
        } finally {
            putenv($prev === false ? 'VAULTER_GC_GRACE_HOURS' : 'VAULTER_GC_GRACE_HOURS='.$prev);
        }
    }

    public function testDeletionGuardFailsClosedWith423WhenCustodyIsUnverified(): void
    {
        $guard = new RequireVerifiedDeletionCustody();
        try {
            $guard->assertCanDelete(new DriveContext(FilesTestScope::COMPANY, 'drive-1', ['node-1'], 'node.purge'));
            self::fail('Unverified deletion custody must fail closed.');
        } catch (NodeDeletionBlockedException $blocked) {
            self::assertSame(423, $blocked->httpStatus());
            self::assertSame('node_deletion_blocked', $blocked->problemCode());
        }
    }

    public function testRecoveryReportsMissingOrModifiedContent(): void
    {
        $action = new VerifyRecoveryAction();
        $manifest = ['current' => ['sha256' => hash('sha256', 'restored'), 'size' => 8]];
        $open = static function (string $name) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $name === 'current' ? 'restored' : 'tampered');
            rewind($stream);

            return $stream;
        };
        self::assertSame(['checked' => 1, 'discrepancies' => []], $action->verify($manifest, $open));
        self::assertSame(['checked' => 2, 'discrepancies' => ['other']], $action->verify($manifest + ['other' => $manifest['current']], $open));
    }

    private function grants(): StreamGrant
    {
        return new StreamGrant(new LaravelStreamGrantCodec(new Encrypter(random_bytes(32), 'aes-256-cbc')));
    }

    /** @return array{SegmentedSecretStreamCipher, resource, string} */
    private function encrypt(string $plain): array
    {
        $source = fopen('php://temp', 'w+b');
        $encrypted = fopen('php://temp', 'w+b');
        fwrite($source, $plain);
        rewind($source);
        $dek = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $cipher = new SegmentedSecretStreamCipher(new SodiumSegments());
        $cipher->encrypt($source, $encrypted, strlen($plain), 'blob-identity', $dek);
        fclose($source);
        rewind($encrypted);

        return [$cipher, $encrypted, $dek];
    }

    private function probe(int $status, array &$requests): S3ConditionalPutProbe
    {
        $client = new S3Client([
            'region' => 'us-east-1', 'version' => 'latest', 'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => static function (CommandInterface $command) use ($status, &$requests) {
                $requests[] = [$command->getName(), $command->toArray()];
                if (count($requests) === 2 && $status !== 200) {
                    return Create::rejectionFor(new AwsException('Conditional write', $command, ['response' => new Response($status)]));
                }

                return Create::promiseFor(new Result(['VersionId' => 'probe-version']));
            },
        ]);

        return new S3ConditionalPutProbe($client, 'vault-test');
    }
}
