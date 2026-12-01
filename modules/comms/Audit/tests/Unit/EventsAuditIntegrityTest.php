<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Testing\ModuleTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\ActiveAuditRole;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditMerkleTree;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Domain\AuditSignedHead;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Transport\NatsJetStreamEventPublisher;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use InvalidArgumentException;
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
        $this->expectException(InvalidArgumentException::class);
        new AuditCursor('18446744073709551615', '9223372036854775808');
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
