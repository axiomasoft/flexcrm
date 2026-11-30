<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueContextBoundaryTest extends TestCase
{
    private string $directory;
    private QueueRegistry $registry;
    private ConnectionHygiene $hygiene;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/queue-keys-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'current', 'keys' => ['current' => base64_encode(str_repeat('k', 32))],
        ], JSON_THROW_ON_ERROR));
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $this->hygiene = new ConnectionHygiene($db);
        $this->registry = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
        $this->registry->register('probe', static fn (array $payload): array => $payload);
    }

    protected function tearDown(): void
    {
        if (is_file($this->directory.'/queue-hmac.json')) {
            unlink($this->directory.'/queue-hmac.json');
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testCanonicalSignatureAndExecution(): void
    {
        $payload = ["\u{E000}" => 'bmp', "\u{10000}" => 'astral', 'null' => null, 'count' => 7, 'ok' => true];
        $envelope = $this->registry->seal('probe', $payload);
        self::assertSame($envelope, $this->registry->seal('probe', array_reverse($payload, true)));
        self::assertLessThan(strpos($envelope, "\u{E000}"), strpos($envelope, "\u{10000}"));
        self::assertEquals($payload, (new QueueContextBoundary($this->registry, $this->hygiene))->run($envelope));
        $job = $this->createMock(Job::class);
        $job->expects(self::once())->method('delete');
        (new QueueContextBoundary($this->registry, $this->hygiene))->fire($job, ['envelope' => $envelope]);
    }

    public function testDualKidRotationAllowsInFlightJobsAndRevokesRetiredKid(): void
    {
        $envelope = $this->registry->seal('probe', ['id' => 'job-1']);
        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'next',
            'keys' => [
                'current' => base64_encode(str_repeat('k', 32)),
                'next' => base64_encode(str_repeat('n', 32)),
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 'job-1'], $this->registry->open($envelope)['payload']);

        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'next',
            'keys' => ['next' => base64_encode(str_repeat('n', 32))],
        ], JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->registry->open($envelope);
    }

    public function testModifiedEnvelopeIsRejected(): void
    {
        $envelope = $this->registry->seal('probe', ['reference' => 'cafe']);
        $this->expectException(InvalidArgumentException::class);
        $this->registry->open(str_replace('cafe', 'food', $envelope));
    }

    public function testRejectsDuplicateJsonKeysAndFloatInRawEnvelope(): void
    {
        try {
            $this->registry->open('{"mac":"a","mac":"b","message":"{}"}');
            self::fail('Duplicate keys must be rejected before json_decode.');
        } catch (JsonException) {
        }

        $this->expectException(JsonException::class);
        $this->registry->open('{"mac":"a","message":"{}","v":1.5}');
    }

    public static function invalidPayloads(): iterable
    {
        yield 'float' => [['amount' => 1.0]];
        yield 'negative zero float' => [['amount' => -0.0]];
        yield 'too large' => [['message' => str_repeat('x', 16385)]];
        yield 'too many keys' => [array_fill_keys(array_map(static fn (int $i): string => 'k'.$i, range(1, 65)), 1)];
        yield 'nested' => [['values' => ['nested']]];
        yield 'outside safe integer range' => [['amount' => PHP_INT_MAX]];
        yield 'serialized model' => [['model' => 'O:19:"Illuminate\\Model":0:{}']];
        yield 'serialized enum' => [['enum' => 'E:17:"App\\Status:Active";']];
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(mixed $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry->seal('probe', $payload);
    }

    public function testRejectsEloquentObjects(): void
    {
        $model = new class extends Model {};
        $this->expectException(InvalidArgumentException::class);
        $this->registry->seal('probe', ['model' => $model]);
    }
}
