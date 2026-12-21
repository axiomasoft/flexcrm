<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Feature\Workflows;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Workflows\Infrastructure\Consumers\SigningEvidenceConsumer;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\FilesSigningEvidenceClient;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SigningEvidenceConsumerTest extends TestCase
{
    public function test_consumer_correlates_event_and_reconciles_with_status_poll_idempotently(): void
    {
        $companyId = UuidV7::generate();
        $envelopeRef = UuidV7::generate();
        $attemptRef = UuidV7::generate();
        $receiptRef = UuidV7::generate();
        $partyRef = UuidV7::generate();
        $evidenceRef = UuidV7::generate();
        $sourceDigest = '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3';
        $artifactDigest = 'c5098787f6fb0e41fa07c1bef5982eaf681fb4d330be47bf936930279f542ce7';

        $consumer = new SigningEvidenceConsumer(liveTransitionEnabled: false);
        $consumer->registerAttemptFixture([
            'companyId' => $companyId,
            'envelopeRef' => $envelopeRef,
            'attemptRef' => $attemptRef,
            'partyRef' => $partyRef,
            'profileVersion' => 3,
            'sourceDigest' => $sourceDigest,
        ]);

        $event = [
            'envelopeRef' => $envelopeRef,
            'evidenceRef' => $evidenceRef,
            'attemptRef' => $attemptRef,
            'receiptRef' => $receiptRef,
            'partyRef' => $partyRef,
            'profileVersion' => 3,
            'operationId' => UuidV7::generate(),
            'sourceDigest' => $sourceDigest,
            'artifactDigest' => $artifactDigest,
            'verdict' => 'valid',
        ];

        // First delivery via outbox event records evidence without triggering live party transition (F9.5).
        $first = $consumer->consume($companyId, $event, 'event', '2026-12-21T06:00:00Z');
        self::assertSame('recorded', $first['status']);
        self::assertSame($evidenceRef, $first['evidenceRef']);
        self::assertFalse($first['partyTransitionTriggered']);

        // Subsequent status poll with same receiptRef/evidenceRef at a later time reconciles idempotently.
        $poll = $consumer->consume($companyId, $event, 'status_poll', '2026-12-21T06:01:30Z');
        self::assertSame('duplicate', $poll['status']);
        self::assertSame($evidenceRef, $poll['evidenceRef']);
        self::assertFalse($poll['partyTransitionTriggered']);

        $stored = $consumer->recordedFor($companyId, $attemptRef, $receiptRef);
        self::assertNotNull($stored);
        self::assertSame(['event', 'status_poll'], $stored['sources']);

        // Conflicting artifactDigest under the same attempt+receipt preserves confirmed outcome and flags conflict.
        $conflict = $consumer->consume($companyId, ['artifactDigest' => str_repeat('f', 64)] + $event, 'event');
        self::assertSame('conflict', $conflict['status']);
        self::assertSame($evidenceRef, $conflict['evidenceRef']);
        self::assertSame($artifactDigest, $consumer->recordedFor($companyId, $attemptRef, $receiptRef)['artifactDigest']);

        // Cross-company event is ignored.
        $otherCompany = $consumer->consume(UuidV7::generate(), $event, 'event');
        self::assertSame('ignored_unmatched', $otherCompany['status']);
    }

    public function test_consumer_rejects_personal_fields_and_file_bytes(): void
    {
        $consumer = new SigningEvidenceConsumer();
        $this->expectException(InvalidArgumentException::class);
        $consumer->consume(UuidV7::generate(), [
            'envelopeRef' => UuidV7::generate(),
            'evidenceRef' => UuidV7::generate(),
            'attemptRef' => UuidV7::generate(),
            'receiptRef' => UuidV7::generate(),
            'partyRef' => UuidV7::generate(),
            'sourceDigest' => str_repeat('a', 64),
            'artifactDigest' => str_repeat('b', 64),
            'verdict' => 'valid',
            'email' => 'signer@example.com',
        ]);
    }

    public function test_evidence_wire_client_refuses_calls_inside_open_transaction(): void
    {
        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(1);
        $db = $this->createMock(DatabaseManager::class);
        $db->method('getConnections')->willReturn(['pgsql' => $conn]);

        $keyRing = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): \FlexChassis\Wire\Signing\WireKey
            {
                throw new RuntimeException('Should not be called.');
            }

            public function verificationKey(string $issuerCell, string $kid): ?\FlexChassis\Wire\Signing\WireKey
            {
                return null;
            }
        };
        $protocol = new WireProtocol(
            new WireHeaderConfig('X-Flex', 'crm', ['central', 'crm', 'files'], 'central'),
            $keyRing,
        );
        $transport = new class implements WireTransportInterface {
            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                throw new RuntimeException('Should not be called inside open transaction.');
            }
        };
        $client = new FilesSigningEvidenceClient(
            new WireClient($protocol, $transport, static fn (): array => ['pgsql' => $conn]),
            $protocol,
            $db,
        );

        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '00000000-0000-7000-8000-000000000001',
            incarnation: '00000000-0000-7000-8000-000000000002',
            scopeId: UuidV7::generate(),
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [],
            actorId: '00000000-0000-7000-8000-000000000003',
            activeRoleId: '00000000-0000-7000-8000-000000000004',
            searchPath: SchemaSearchPath::from(['workflows', 'ext']),
            activeRoleSlug: 'admin',
            scopeGucNoun: 'company',
        );

        $this->expectException(RuntimeException::class);
        $_ = $client->status($scope, UuidV7::generate(), UuidV7::generate(), UuidV7::generate(), UuidV7::generate());
    }
}
