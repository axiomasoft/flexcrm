<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\Contracts\EventPublisherInterface;
use FlexChassis\Outbox\Transport\NatsJetStreamTriggerSeam;
use FlexChassis\Outbox\Transport\NatsPublishBridgeInterface;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Testing\ModuleTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Actions\AppendEncryptedAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Actions\VerifyAuditHistoryAction;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Application\Ports\AuditTransportState;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use FlexCrm\Modules\Audit\Domain\ActiveAuditRole;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditMerkleTree;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Domain\AuditSignedHead;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditEncryptionPolicy;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditSignedGrant;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AuditIngestor;
use FlexCrm\Modules\Audit\Infrastructure\Transport\NatsJetStreamEventPublisher;
use FlexCrm\Modules\Audit\Infrastructure\Transport\PostgresOutboxEventPublisher;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use UnexpectedValueException;

final class EventsAuditIntegrityTest extends ModuleTestCase
{
    public function testStrictProjectionAndCiphertextCommitment(): void
    {
        $row = $this->row();
        self::assertSame(['type' => 'human', 'id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE,
            'ip_hash' => 'key-1:'.str_repeat('f', 64)], $row['actor_json']);
        self::assertSame(AuditRedactor::CHANGE, $row['before_diff']);
        self::assertSame(AuditRedactor::CHANGE, $row['after_diff']);
        $canonical = $this->canonical();
        $row['pii_diff_ciphertext'] = '00112233';
        $row['pii_subject_key_id'] = Fixture::ENTITY;
        $public = AuditCanonicalRow::project($row);
        self::assertArrayNotHasKey('pii_diff_ciphertext', $public);
        self::assertSame(hash('sha256', "\x00".$canonical->encode($public), true), $canonical->leaf($row));
        self::assertSame($canonical->leaf($row), $canonical->leaf($public));
        self::assertNotSame($canonical->leaf($row), $canonical->leaf(array_replace($row, ['pii_diff_ciphertext' => '00112234'])));
        foreach (['private@example.test', 'private content', 'Raw Name', '192.0.2.1', '+1 555 0100', 'private agent'] as $pii) {
            self::assertStringNotContainsString($pii, $canonical->encode($public));
        }
    }

    public function testAnonymousActorCannotRetainCorrelationFields(): void
    {
        $row = (new AuditRedactor())->redact(Fixture::input(), Fixture::COMPANY, Fixture::ENTITY, [
            'type' => 'anonymous', 'id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE, 'ip_hash' => 'key:'.str_repeat('a', 64),
        ], '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');
        self::assertSame(['type' => 'anonymous'], $row['actor_json']);
        self::assertNull($row['traceparent']);
    }

    public function testRfc6962PromotesOddLeavesAndRejectsExtraProofNodes(): void
    {
        $leaves = array_map(static fn (string $x): string => hash('sha256', "\x00".$x, true), ['a', 'b', 'c', 'd', 'e']);
        [$a, $b, $c, $d, $e] = $leaves;
        $node = static fn (string $left, string $right): string => hash('sha256', "\x01".$left.$right, true);
        $four = $node($node($a, $b), $node($c, $d));
        $tree = new AuditMerkleTree($leaves);
        self::assertSame($node($four, $e), $tree->root());
        self::assertSame([$four], $tree->path(4));
        foreach ($leaves as $index => $leaf) {
            $path = $tree->path($index);
            self::assertTrue(AuditMerkleTree::verify($leaf, $index, 5, $path, $tree->root()));
            self::assertFalse(AuditMerkleTree::verify($leaf, $index, 5, [...$path, $leaf], $tree->root()));
        }
    }

    public function testChangingOneStoredByteInvalidatesAnEd25519Proof(): void
    {
        $canonical = $this->canonical();
        $row = $this->row();
        $row['leaf_hash'] = bin2hex($canonical->leaf($row));
        $previous = str_repeat('0', 64);
        $proof = [
            'account_id' => Fixture::ACCOUNT, 'partition_name' => 'sys_audit_log_2026_06',
            'tx_id_min' => $row['tx_id'], 'tx_id_max' => $row['tx_id'], 'seq_min' => $row['seq'], 'seq_max' => $row['seq'],
            'leaf_count' => 1, 'merkle_root' => $row['leaf_hash'], 'prev_chain_hash' => $previous,
            'chain_hash' => hash('sha256', hex2bin($previous).hex2bin($row['leaf_hash'])),
            'leaf_index' => 0, 'inclusion_path' => [], 'signing_key_id' => 'test-key',
        ];
        $pair = sodium_crypto_sign_seed_keypair(str_repeat("\x07", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $proof['ed25519_signature'] = bin2hex(sodium_crypto_sign_detached(
            AuditSignedHead::payload($canonical, $proof), sodium_crypto_sign_secretkey($pair),
        ));
        $signer = $this->createStub(AuditSigner::class);
        $key = sodium_crypto_sign_publickey($pair);
        $signer->method('verify')->willReturnCallback(static fn (string $kid, string $data, string $sig): bool =>
            $kid === 'test-key' && sodium_crypto_sign_verify_detached(sodium_hex2bin($sig), $data, $key));
        $verifier = new AuditMerkleVerifier($canonical, $signer);
        $verifier->verify($row, $proof);

        $row['entity_id'][35] = '2';
        $this->expectException(UnexpectedValueException::class);
        $verifier->verify($row, $proof);
    }

    public function testChangingActiveRoleInvalidatesThePriorGrant(): void
    {
        self::assertTrue((new ActiveAuditRole(Fixture::scope(), Fixture::ROLE, ['audit.log.view']))->mayView());
        self::assertFalse((new ActiveAuditRole(Fixture::scope(role: Fixture::ANOTHER_ROLE), Fixture::ROLE, ['audit.log.view']))->mayView());
        self::assertFalse((new ActiveAuditRole(Fixture::scope(role: Fixture::ANOTHER_ROLE), Fixture::ANOTHER_ROLE, []))->mayView());
    }

    public function testCursorSupportsFullXid8AndRejectsOverflowingBigint(): void
    {
        self::assertSame('18446744073709551615', (new AuditCursor('18446744073709551615', '9223372036854775807'))->txId);
        self::assertFalse((new AuditCursor('18446744073709551615'))->isAtOrBefore(new AuditCursor('18446744073709551614')));
        $this->expectException(InvalidArgumentException::class);
        new AuditCursor('18446744073709551615', '9223372036854775808');
    }

    public function testVerificationDistinguishesAnUnsealedTailFromAMissingFinalizedMembership(): void
    {
        $scope = Fixture::scope(role: null);
        $row = $this->row();
        $log = $this->createStub(AuditLogRepository::class);
        $log->method('export')->willReturn(['snapshot_xmin' => '43', 'events' => [$row]]);
        $seals = $this->createStub(AuditSeals::class);
        $seals->method('proof')->willReturn(null);
        $seals->method('cursor')->willReturnOnConsecutiveCalls(new AuditCursor('42', '11'), new AuditCursor('42', '12'));
        $verify = new VerifyAuditHistoryAction($log, $seals, new AuditMerkleVerifier($this->canonical(), $this->createStub(AuditSigner::class)));

        self::assertSame(['verified' => 0, 'unsealed' => 1], $verify->handle($scope, null));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing Merkle membership within the finalized audit range');
        $verify->handle($scope, null);
    }

    public function testOutboxOriginUsesAnOpaqueIdentifier(): void
    {
        $origin = 'external:thread-42';
        $log = $this->createMock(AuditLogRepository::class);
        $log->expects(self::once())->method('append')->willReturnCallback(function ($scope, array $row) use ($origin): string {
            self::assertSame(Uuid::uuid5(Fixture::ACCOUNT, "flexcrm.audit.origin.v1\0comms\0entity\0".$origin)->toString(), $row['entity_id']);
            self::assertSame(AuditRedactor::CHANGE, $row['after_diff']);

            return Fixture::ENTITY;
        });
        $event = (new OutboxWriter())->buildEnvelope(
            eventId: Fixture::ENTITY, eventType: 'messenger.message.updated', producerCell: 'comms', routingScope: 'intra_account',
            accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: $origin,
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'thread', orderingSeq: 1,
            revision: 1, traceparent: null, payload: ['after_diff' => ['body' => 'private']],
        );
        $time = $event->occurredAt->format(DATE_ATOM);
        $ingestor = new AuditIngestor(new AppendAuditRecordAction(new AuditRedactor(), $log),
            static fn (?string $company) => Fixture::scope(company: $company, role: null));
        $ingestor->handle(new ConsumedDelivery(Fixture::ACTOR, $time, Fixture::ENTITY, $time, Fixture::ROLE, 1, 1, 0, $event));
    }

    public function testJetStreamConfigurationUsesPerAccountFnv1aAndSixtyFourFileStreams(): void
    {
        $router = NatsJetStreamEventPublisher::router();
        $streams = NatsJetStreamEventPublisher::streams();
        $shard = (int) hexdec(hash('fnv1a32', str_replace('-', '', Fixture::ACCOUNT))) % 64;
        self::assertSame($shard, $router->shardFor(Fixture::ACCOUNT));
        self::assertCount(64, $streams);
        self::assertSame('FLEXCRM_EVT_S00', $streams[0]['name']);
        self::assertSame('FLEXCRM_EVT_S63', $streams[63]['name']);
        self::assertSame('file', $streams[$shard]['storage']);
        self::assertSame(3, $streams[$shard]['num_replicas']);
    }

    public function testRedactorAcceptsCanonicalMultiCellEventsAndRejectsUntrustedNames(): void
    {
        $redactor = new AuditRedactor();
        $actor = ['type' => 'system'];
        $canonicalPairs = [
            ['tenancy.account.activated', 'account'],
            ['cns.ks_act.approved', 'ks_act'],
            ['vaulter.node.created', 'node'],
            ['messenger.message.updated', 'message'],
            ['ai.tool.audited', 'tool'],
        ];
        foreach ($canonicalPairs as [$action, $entity]) {
            $row = $redactor->redact(
                array_replace(Fixture::input(), ['action' => $action, 'entity_type' => $entity]),
                Fixture::COMPANY,
                Fixture::ENTITY,
                $actor,
                null,
            );
            self::assertSame($action, $row['action']);
            self::assertSame($entity, $row['entity_type']);
        }

        foreach ([
            ['alice.bob', 'alice'],
            ['messenger.message.updated', 'deal'],
            ['unregistered.event.happened', 'message'],
        ] as [$badAction, $badEntity]) {
            try {
                $redactor->redact(
                    array_replace(Fixture::input(), ['action' => $badAction, 'entity_type' => $badEntity]),
                    Fixture::COMPANY,
                    Fixture::ENTITY,
                    $actor,
                    null,
                );
                self::fail("Expected rejection for {$badAction}/{$badEntity}.");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testOutboxIngestorEnforcesProducerCellAndEncryptsThroughEntitlementPolicy(): void
    {
        $dir = sys_get_temp_dir().'/audit-ingestor-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $previous = getenv('AUDIT_PII_ENTITLEMENT_FILE');
        putenv('AUDIT_PII_ENTITLEMENT_FILE=entitlement');
        try {
            $keys = sodium_crypto_sign_keypair();
            file_put_contents($dir.'/entitlement-verification.json', json_encode([
                'keys' => ['k1' => base64_encode(sodium_crypto_sign_publickey($keys))],
            ], JSON_THROW_ON_ERROR));
            $jcs = new JcsCanonicalizer();
            $encode = static fn (array $data): string => sodium_bin2base64(
                $jcs->canonicalize(json_encode($data, JSON_THROW_ON_ERROR), zeroFloat: true),
                SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
            );
            $unsigned = $encode(['alg' => 'EdDSA', 'kid' => 'k1', 'typ' => 'flexcrm-audit-entitlement+jwt'])
                .'.'.$encode([
                    'account_id' => Fixture::ACCOUNT, 'incarnation' => Fixture::scope()->incarnation, 'policy_epoch' => 1,
                    'base_plan' => 'holding_enterprise@2026-01', 'subject_encryption_opt_in' => true,
                    'aud' => 'comms-audit', 'iat' => time(), 'exp' => time() + 30,
                ]);
            $token = $unsigned.'.'.sodium_bin2base64(
                sodium_crypto_sign_detached($unsigned, sodium_crypto_sign_secretkey($keys)),
                SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
            );
            file_put_contents($dir.'/entitlement', $token);

            $intentPrepared = false;
            $appended = [];
            $log = $this->createMock(AuditLogRepository::class);
            $log->expects(self::once())->method('append')->willReturnCallback(function ($scope, array $row) use (&$appended): string {
                $appended = $row;

                return Fixture::ENTITY;
            });
            $intents = $this->createMock(AuditEncryptionIntents::class);
            $intents->expects(self::once())->method('prepare')->willReturnCallback(function () use (&$intentPrepared): void {
                $intentPrepared = true;
            });
            $kms = $this->createMock(AuditSubjectEncryption::class);
            $kms->expects(self::once())->method('encrypt')->willReturnCallback(function () use (&$intentPrepared): array {
                self::assertTrue($intentPrepared);

                return ['pii_diff_ciphertext' => 'bada55', 'pii_subject_key_id' => Fixture::ENTITY];
            });

            $append = new AppendAuditRecordAction(new AuditRedactor(), $log);
            $ingestor = new AuditIngestor(
                $append,
                static fn (?string $company) => Fixture::scope(company: $company, role: null),
                new AuditEncryptionPolicy(new FileSecrets($dir), new AuditSignedGrant(new FileSecrets($dir), new JcsCanonicalizer())),
                new AppendEncryptedAuditRecordAction($append, $intents, $kms),
            );

            $event = (new OutboxWriter())->buildEnvelope(
                eventId: Fixture::ENTITY, eventType: 'cns.ks_act.approved', producerCell: 'crm', routingScope: 'intra_account',
                accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: 'ks-act:99',
                actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'ks-act', orderingSeq: 1,
                revision: 1, traceparent: null, payload: ['pii_subject_id' => Fixture::ACTOR, 'after_diff' => ['secret' => 'v']],
            );
            $time = $event->occurredAt->format(DATE_ATOM);
            $ingestor->handle(new ConsumedDelivery(Fixture::ACTOR, $time, Fixture::ENTITY, $time, Fixture::ROLE, 1, 1, 0, $event));
            self::assertSame('cns.ks_act.approved', $appended['action']);
            self::assertSame('ks_act', $appended['entity_type']);
            self::assertSame('bada55', $appended['pii_diff_ciphertext']);
            self::assertSame(Fixture::ENTITY, $appended['pii_subject_key_id']);

            $spoofed = (new OutboxWriter())->buildEnvelope(
                eventId: '0194f3a2-0000-7000-8000-000000000302', eventType: 'crm.deal.won', producerCell: 'files', routingScope: 'intra_account',
                accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: Fixture::ENTITY,
                actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'deal', orderingSeq: 1,
                revision: 1, traceparent: null, payload: ['after_diff' => ['amount' => 10]],
            );
            $this->expectException(InvalidArgumentException::class);
            $ingestor->handle(new ConsumedDelivery(Fixture::ACTOR, $time, '0194f3a2-0000-7000-8000-000000000302', $time, Fixture::ROLE, 1, 1, 0, $spoofed));
        } finally {
            putenv($previous === false ? 'AUDIT_PII_ENTITLEMENT_FILE' : 'AUDIT_PII_ENTITLEMENT_FILE='.$previous);
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testNatsPublisherFlushesDeferredMessagesOutsideTransactions(): void
    {
        $txLevel = 0;
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int { return $txLevel; });
        $db->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void { ++$txLevel; });
        $db->method('commit')->willReturnCallback(static function () use (&$txLevel): void { --$txLevel; });
        $db->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void { --$txLevel; });
        $db->method('statement')->willReturn(true);
        $db->method('scalar')->willReturn(true);
        $db->method('selectOne')->willReturnCallback(static fn (string $sql): object => str_contains($sql, 'publish_event_v1')
            ? (object) ['created_at' => '2026-06-02T00:00:00Z']
            : (object) ['binding_ok' => true, 'backend_pid' => 1]);

        $primaryOutbox = $this->createStub(EventPublisherInterface::class);
        $bridge = $this->createMock(NatsPublishBridgeInterface::class);
        $bridge->expects(self::once())->method('publish')->willReturnCallback(static function () use (&$txLevel): bool {
            self::assertSame(0, $txLevel);

            return true;
        });
        $seam = new NatsJetStreamTriggerSeam(
            $primaryOutbox,
            $this->createStub(DirtySetSignalInterface::class),
            new OutboxWriter(),
            NatsJetStreamEventPublisher::router(),
            $bridge,
        );
        $state = $this->createStub(AuditTransportState::class);
        $state->method('active')->willReturn(true);
        $publisher = new NatsJetStreamEventPublisher(
            $db,
            new PostgresOutboxEventPublisher($this->createStub(AuditOutboxCarrier::class)),
            $state,
            $seam,
        );
        $event = (new OutboxWriter())->buildEnvelope(
            eventId: Fixture::ENTITY, eventType: 'messenger.message.updated', producerCell: 'comms', routingScope: 'intra_account',
            accountId: Fixture::ACCOUNT, scopeId: Fixture::COMPANY, originScopeType: 'entity', originScopeId: Fixture::ENTITY,
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'thread', orderingSeq: 1,
            revision: 1, traceparent: null, payload: ['after_diff' => ['ok' => true]],
        );

        $receipt = $publisher->publish(Fixture::scope(role: null), $event, ['analytics']);
        self::assertSame(Fixture::ENTITY, $receipt->eventId);
    }

    private function row(): array
    {
        return (new AuditRedactor())->redact(Fixture::input(), Fixture::COMPANY, Fixture::ENTITY, [
            'type' => 'human', 'id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE, 'email' => 'private@example.test',
            'ip_hash' => 'key-1:'.str_repeat('f', 64),
        ], null) + ['id' => Fixture::ENTITY, 'seq' => '12', 'tx_id' => '42', 'created_at' => '2026-06-02T00:00:00.000000Z'];
    }

    private function canonical(): AuditCanonicalRow
    {
        return new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer()));
    }
}
