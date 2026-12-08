<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Security;

use DateTimeImmutable;
use DOMDocument;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Application\Actions\ReconcileCalDavPullAction;
use FlexCrm\Modules\Calendar\Application\Actions\RecordCalendarChangeAction;
use FlexCrm\Modules\Calendar\Application\Services\CalDavThreePhaseSyncHandler;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalDavTransport;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Calendar\Contracts\SyncKeyRing;
use FlexCrm\Modules\Calendar\Domain\CalSyncJcsHasher;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Calendar\Domain\RruleFirewall;
use FlexCrm\Modules\Calendar\Infrastructure\CaldavEventCodec;
use FlexCrm\Modules\Calendar\Infrastructure\JcsCanonicalCalendarJson;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\PgCaldavObjectRepository;
use FlexCrm\Modules\Calendar\Infrastructure\SodiumSyncSecretCipher;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabre\DAV\Server;
use Sabre\HTTP\Request;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

require_once dirname(__DIR__).'/bootstrap.php';

final class CalDavThreePhaseEchoAndSecretRotationTest extends TestCase
{
    #[DataProvider('resultLimits')]
    public function testResultOverflowReturnsTheDavLimitPostcondition(string $operation, int $rows, ?string $token, ?int $limit): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec("ATTACH DATABASE ':memory:' AS office_ops");
        $pdo->exec('CREATE TABLE office_ops.cal_events (calendar_id text, ical_object_uri text, status text)');
        $pdo->exec('CREATE TABLE office_ops.cal_calendar_changes (calendar_id text, sync_token_seq integer, object_uri text, change_kind text)');
        $events = $pdo->prepare("INSERT INTO office_ops.cal_events VALUES ('calendar', ?, 'active')");
        $changes = $pdo->prepare("INSERT INTO office_ops.cal_calendar_changes VALUES ('calendar', ?, ?, 'modified')");
        for ($i = 1; $i <= $rows; ++$i) {
            $uri = $i.'.ics';
            $events->execute([$uri]);
            $changes->execute([$i + 1, $rows > 1000 ? 'repeated.ics' : $uri]);
        }
        $db = new SQLiteConnection($pdo);
        $repository = new PgCaldavObjectRepository();
        $calendar = (object) ['id' => 'calendar', 'sync_token_seq' => $rows + 1];
        if ($rows === 2) {
            self::assertCount(2, $repository->objects($db, $calendar->id));
        }

        $sapi = new class extends Sapi {
            public static function sendResponse(ResponseInterface $response): void {}
        };
        $server = new Server([], $sapi);
        $server->setBaseUri('/');
        $server->httpRequest = new Request('REPORT', '/', ['Content-Type' => 'application/xml'],
            '<d:sync-collection xmlns:d="DAV:"><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>');
        $server->on('method:REPORT', static function () use ($operation, $repository, $db, $calendar, $token, $limit): void {
            if ($operation === 'objects') {
                $repository->objects($db, $calendar->id);
            } else {
                $repository->changes($db, $calendar, $token, $limit);
            }
        }, 1);
        $server->start();

        self::assertSame(403, $server->httpResponse->getStatus());
        self::assertStringStartsWith('application/xml', $server->httpResponse->getHeader('Content-Type'));
        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML($server->httpResponse->getBodyAsString()));
        self::assertSame(1, $xml->getElementsByTagNameNS('DAV:', 'number-of-matches-within-limits')->length);
    }

    /** @return array<string, array{string, int, ?string, ?int}> */
    public static function resultLimits(): array
    {
        return [
            'object count' => ['objects', 1001, null, null],
            'initial client limit' => ['changes', 2, null, 1],
            'change row count before coalescing' => ['changes', 1001, '1', null],
            'incremental client limit' => ['changes', 2, '1', 1],
        ];
    }

    public function testReformattedIcalendarHashesToTheSameValue(): void
    {
        $firewall = new RruleFirewall();
        $codec = new CaldavEventCodec(new RecurrenceEngine($firewall), $firewall);
        $hashes = new CalSyncJcsHasher(new JcsCanonicalCalendarJson(new JcsCanonicalizer()));
        $ical = static fn (string $props): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\n"
            .$props."\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $before = $codec->parse($ical("UID:item\r\nDTSTART:20261101T053000Z\r\nSUMMARY:Consultation planning\r\nDTSTAMP:20261001T120000Z"));
        $after = $codec->parse($ical("DTSTAMP:20261002T120000Z\r\nSUMMARY:Consultation\r\n  planning\r\nDTSTART:20261101T053000Z\r\nUID:item"));
        $hash = $hashes->hash($before['semantics']);
        self::assertMatchesRegularExpression('/^jcs-sha256-v1:[0-9a-f]{64}$/', $hash);
        self::assertTrue($hashes->isEcho($hashes->hash($after['semantics']), '"etag-new"', $hash, '"etag-old"'));
    }

    public function testPullAndPushRunAfterTheirDatabaseTransactionsHaveClosed(): void
    {
        $company = '01947f29-7c00-7000-8000-000000000001';
        $id = '01947f29-7c00-7000-8000-000000000002';
        $key = random_bytes(32);
        $cipher = new SodiumSyncSecretCipher();
        $secret = $cipher->encrypt($key, $company, $id, 1, '["calendar","secret"]');
        $connection = (object) ['id' => $id, 'company_id' => $company, 'provider' => 'caldav',
            'sync_cursor' => 'sync:1', 'sync_revision' => 1, 'endpoint' => 'https://calendar.example/events/',
            'secret_key_version' => 1, 'nonce_hex' => bin2hex($secret['nonce']), 'ciphertext_hex' => bin2hex($secret['ciphertext'])];
        $db = $this->createStub(Connection::class);
        $scope = new ScopeContext('flexcrm', $company, 'fixture', $company, ScopeMode::Scoped, [$company], null, null,
            SchemaSearchPath::from(['office_ops', 'pg_temp']), scopeGucNoun: 'company');
        $open = false;
        $sequence = [];
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static function (callable $work) use (&$open): mixed {
            self::assertFalse($open);
            $open = true;
            try {
                return $work();
            } finally {
                $open = false;
            }
        });
        $database->method('isActive')->willReturnCallback(static function () use (&$open): bool {
            return $open;
        });
        $database->method('scope')->willReturn($scope);
        $database->method('connection')->willReturn($db);
        $store = $this->createMock(CalendarSyncStore::class);
        $store->method('connection')->willReturn($connection);
        $store->method('map')->willReturn((object) ['id' => 'map']);
        $store->method('claim')->willReturnOnConsecutiveCalls((object) [
            'href' => '/events/item.ics', 'id' => 'intent', 'cal_event_id' => 'event', 'ical_data' => 'event ical', 'etag' => '"one"',
        ], null);
        $store->expects(self::once())->method('checkpoint')->willReturnCallback(static function () use (&$open, &$sequence): void {
            self::assertTrue($open);
            $sequence[] = 'reconcile';
        });
        $store->expects(self::once())->method('finish')->willReturnCallback(static function ($db, $claim, $status, $etag) use (&$open, &$sequence): void {
            self::assertTrue($open);
            self::assertSame(['pushed', '"two"'], [$status, $etag]);
            $sequence[] = 'finish';
        });
        $transport = $this->createMock(CalDavTransport::class);
        $transport->expects(self::once())->method('pull')->willReturnCallback(static function () use (&$open, &$sequence): array {
            self::assertFalse($open);
            $sequence[] = 'pull';

            return ['cursor' => 'sync:2', 'items' => [], 'complete' => false];
        });
        $transport->expects(self::once())->method('put')->willReturnCallback(static function ($endpoint, $credentials, $href, $ical, $etag) use (&$open, &$sequence): array {
            self::assertFalse($open);
            self::assertSame(['["calendar","secret"]', '/events/item.ics', 'event ical', '"one"'], [$credentials, $href, $ical, $etag]);
            $sequence[] = 'push';

            return ['status' => 204, 'etag' => '"two"'];
        });
        $keys = $this->createStub(SyncKeyRing::class);
        $keys->method('key')->willReturn($key);
        $codec = $this->createStub(CaldavCodec::class);
        $codec->method('parse')->willReturn(['fields' => ['ical_uid' => 'item'], 'semantics' => ['uid' => 'item']]);
        $events = $this->createStub(CalendarEventStore::class);
        $objects = $this->createStub(CaldavObjectStore::class);
        $hasher = new CalSyncJcsHasher(new JcsCanonicalCalendarJson(new JcsCanonicalizer()));
        $materialize = new MaterializeOccurrencesAction($events, new RecurrenceEngine(new RruleFirewall()));
        $wakeups = new CalendarWakeupScheduler($this->createStub(WakeupScheduler::class));
        $changes = new RecordCalendarChangeAction($events, $objects, $store, $codec, $this->createStub(CalendarWakeupStore::class), $wakeups);
        $reconcile = new ReconcileCalDavPullAction($store, $events, $objects, $hasher, $codec, $materialize, $changes, $wakeups);

        self::assertSame(['pulled' => 0, 'pushed' => 1],
            (new CalDavThreePhaseSyncHandler($database, $store, $transport, $codec, $hasher, $keys, $cipher, $reconcile))->execute($id));
        self::assertSame(['pull', 'reconcile', 'push', 'finish'], $sequence);
    }

    public function testCiphertextUsesFreshNonceAndAuthenticatesTenantConnectionAndVersion(): void
    {
        $cipher = new SodiumSyncSecretCipher();
        $key = random_bytes(32);
        $first = $cipher->encrypt($key, 'account-a', 'connection-a', 1, 'secret');
        $second = $cipher->encrypt($key, 'account-a', 'connection-a', 1, 'secret');
        self::assertSame(24, strlen($first['nonce']));
        self::assertNotSame($first, $second);
        self::assertStringNotContainsString('secret', $first['ciphertext']);
        self::assertSame('secret', $cipher->decrypt($key, 'account-a', 'connection-a', 1, $first['nonce'], $first['ciphertext']));
        foreach ([['account-b', 'connection-a', 1], ['account-a', 'connection-b', 1], ['account-a', 'connection-a', 2]] as [$account, $connection, $version]) {
            try {
                $cipher->decrypt($key, $account, $connection, $version, $first['nonce'], $first['ciphertext']);
                self::fail('AAD tampering was accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('Calendar credential authentication failed.', $error->getMessage());
            }
        }
    }

    public function testSecretRotationThresholds(): void
    {
        $rotated = new DateTimeImmutable('2026-01-01T00:00:00Z');
        self::assertSame('ok', SodiumSyncSecretCipher::rotationStatus($rotated, $rotated->modify('+179 days')));
        self::assertSame('soft_due', SodiumSyncSecretCipher::rotationStatus($rotated, $rotated->modify('+180 days')));
        self::assertSame('soft_due', SodiumSyncSecretCipher::rotationStatus($rotated, $rotated->modify('+365 days')));
        self::assertSame('overdue_alert', SodiumSyncSecretCipher::rotationStatus($rotated, $rotated->modify('+365 days +1 second')));
    }
}
