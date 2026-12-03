<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

#[Group('postgres')]
final class MessengerCompanyIsolationTest extends ServiceComponentTestCase
{
    public function testCompanyACannotReadOrWriteCompanyBThroughRuntimePdo(): void
    {
        $pdo = $this->runtimeConnection()->getPdo();
        self::assertSame('messenger_runtime', $pdo->query('SELECT current_user')->fetchColumn());
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query('SHOW server_version_num')->fetchColumn());
        $pdo->beginTransaction();
        try {
            $this->setCompany($pdo, Fixture::COMPANY_B);
            $this->seedCompanyB($pdo);
            self::assertSame(1, (int) $pdo->query('SELECT count(*) FROM messenger.msg_channel_scopes')->fetchColumn());

            $this->setCompany($pdo, Fixture::COMPANY_A);
            foreach ([
                'SELECT count(*) FROM messenger.msg_channel_scopes',
                'SELECT count(*) FROM messenger.msg_member_watermarks',
                'SELECT count(*) FROM messenger.msg_search_index',
                'SELECT count(*) FROM messenger.chatom_msg_channels c JOIN messenger.msg_channel_scopes s ON c.id = s.chatom_channel_id',
                'SELECT count(*) FROM messenger.chatom_msg_messages m JOIN messenger.msg_channel_scopes s ON m.channel_id = s.chatom_channel_id',
                'SELECT count(*) FROM messenger.chatom_msg_members m JOIN messenger.msg_channel_scopes s ON m.channel_id = s.chatom_channel_id',
            ] as $query) {
                self::assertSame(0, (int) $pdo->query($query)->fetchColumn(), $query);
            }

            foreach ([
                'UPDATE messenger.msg_channel_scopes SET is_frozen = true',
                'UPDATE messenger.msg_member_watermarks SET last_read_seq = 1',
                "UPDATE messenger.msg_search_index SET body_normalized = 'changed'",
                'UPDATE messenger.chatom_msg_channels c SET frozen = true FROM messenger.msg_channel_scopes s WHERE c.id = s.chatom_channel_id',
                "UPDATE messenger.chatom_msg_messages m SET body = 'changed' FROM messenger.msg_channel_scopes s WHERE m.channel_id = s.chatom_channel_id",
            ] as $query) {
                self::assertSame(0, $pdo->exec($query), $query);
            }

            $pdo->exec('SAVEPOINT denied');
            try {
                $this->sql($pdo, "INSERT INTO messenger.msg_channel_scopes
                    (chatom_channel_id, company_id, visibility_scope, channel_kind, created_by)
                    VALUES (?, ?, 'company_private', 'team_private', ?)", [
                    Fixture::CHANNEL, Fixture::COMPANY_B, Fixture::ACTOR,
                ]);
                self::fail('RLS accepted a write into Company B.');
            } catch (PDOException $failure) {
                self::assertSame('42501', $failure->getCode());
                $pdo->exec('ROLLBACK TO SAVEPOINT denied');
            }
        } finally {
            $pdo->rollBack();
        }
    }

    public function testScopedHoldingDirectMembersCanUpdateTheChannelAndTheirReadWatermark(): void
    {
        $pdo = $this->runtimeConnection()->getPdo();
        $pdo->beginTransaction();
        try {
            $this->setCompany($pdo, Fixture::COMPANY_A);
            $this->sql($pdo, "INSERT INTO messenger.chatom_msg_channels (id, type, created_by_type, created_by_id)
                VALUES (?, 'direct', 'user', ?)", [Fixture::CHANNEL, Fixture::ACTOR]);
            $this->sql($pdo, "INSERT INTO messenger.chatom_msg_members (id, channel_id, actor_type, actor_id, channel_role, joined_at)
                VALUES (?, ?, 'user', ?, 'owner', now()), (?, ?, 'user', ?, 'member', now())", [
                Fixture::ACTOR, Fixture::CHANNEL, Fixture::ACTOR, Fixture::RECIPIENT, Fixture::CHANNEL, Fixture::RECIPIENT,
            ]);
            $this->sql($pdo, "INSERT INTO messenger.msg_channel_scopes
                (chatom_channel_id, visibility_scope, channel_kind, is_cross_company, created_by)
                VALUES (?, 'holding_dm', 'direct', true, ?) ON CONFLICT DO NOTHING", [Fixture::CHANNEL, Fixture::ACTOR]);
            self::assertSame(1, $pdo->exec('UPDATE messenger.msg_channel_scopes SET last_message_seq = 2'));
            $pdo->exec('SAVEPOINT hold_acl');
            try {
                $pdo->exec('UPDATE messenger.msg_channel_scopes SET is_frozen = true');
                self::fail('A scoped member changed holding channel ACL state.');
            } catch (PDOException $failure) {
                self::assertSame('42501', $failure->getCode());
                $pdo->exec('ROLLBACK TO SAVEPOINT hold_acl');
            }

            $this->setCompany($pdo, Fixture::COMPANY_B, Fixture::RECIPIENT);
            $markRead = 'INSERT INTO messenger.msg_member_watermarks (chatom_channel_id, user_id, last_read_seq)
                VALUES (?, ?, ?) ON CONFLICT (chatom_channel_id, user_id) DO UPDATE SET last_read_seq = EXCLUDED.last_read_seq';
            $this->sql($pdo, $markRead, [Fixture::CHANNEL, Fixture::RECIPIENT, '1']);
            $this->sql($pdo, $markRead, [Fixture::CHANNEL, Fixture::RECIPIENT, '2']);
            self::assertSame(2, (int) $pdo->query('SELECT last_read_seq FROM messenger.msg_member_watermarks')->fetchColumn());

            $this->setCompany($pdo, Fixture::COMPANY_B, Fixture::ROLE);
            self::assertSame(0, (int) $pdo->query('SELECT count(*) FROM messenger.msg_channel_scopes')->fetchColumn());
            self::assertSame(0, $pdo->exec('UPDATE messenger.msg_channel_scopes SET last_message_seq = 3'));
            $this->expectException(PDOException::class);
            $this->expectExceptionCode(42501);
            $this->sql($pdo, $markRead, [Fixture::CHANNEL, Fixture::ROLE, '1']);
        } finally {
            $pdo->rollBack();
        }
    }

    private function setCompany(PDO $pdo, string $company, string $actor = Fixture::ACTOR): void
    {
        $this->sql($pdo, "SELECT
            pg_catalog.set_config('flexcrm.account_id', ?, true),
            pg_catalog.set_config('flexcrm.company_id', ?, true),
            pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
            pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
            pg_catalog.set_config('flexcrm.actor_id', ?, true),
            pg_catalog.set_config('flexcrm.active_role_id', ?, true)", [
            Fixture::ACCOUNT, $company, '{'.$company.'}', $actor, Fixture::ROLE,
        ]);
    }

    private function seedCompanyB(PDO $pdo): void
    {
        $this->sql($pdo, "INSERT INTO messenger.chatom_msg_channels (id, type, created_by_type, created_by_id)
            VALUES (?, 'team_private', 'user', ?)", [Fixture::CHANNEL, Fixture::ACTOR]);
        $this->sql($pdo, "INSERT INTO messenger.chatom_msg_members (id, channel_id, actor_type, actor_id, channel_role, joined_at)
            VALUES (?, ?, 'user', ?, 'owner', now())", [Fixture::ACTOR, Fixture::CHANNEL, Fixture::ACTOR]);
        $this->sql($pdo, "INSERT INTO messenger.msg_channel_scopes (chatom_channel_id, company_id, visibility_scope, channel_kind, created_by)
            VALUES (?, ?, 'company_private', 'team_private', ?)", [Fixture::CHANNEL, Fixture::COMPANY_B, Fixture::ACTOR]);
        $this->sql($pdo, 'INSERT INTO messenger.msg_member_watermarks (chatom_channel_id, company_id, user_id)
            VALUES (?, ?, ?)', [Fixture::CHANNEL, Fixture::COMPANY_B, Fixture::ACTOR]);
        $this->sql($pdo, "INSERT INTO messenger.chatom_msg_messages (id, channel_id, position, position_source, sender_type, sender_id, type, status)
            VALUES (?, ?, 1, 'commit', 'user', ?, 'regular', 'sent')", [Fixture::MESSAGE, Fixture::CHANNEL, Fixture::ACTOR]);
        $this->sql($pdo, "INSERT INTO messenger.msg_search_index (message_id, chatom_channel_id, company_id, sender_id,
                space_key, visibility_scope, message_visibility, body_normalized, message_created_at)
            VALUES (?, ?, ?, ?, 'messenger', 'company_private', 'internal_team', 'company B example', now())", [
            Fixture::MESSAGE, Fixture::CHANNEL, Fixture::COMPANY_B, Fixture::ACTOR,
        ]);
    }

    /** @param list<string> $bindings */
    private function sql(PDO $pdo, string $sql, array $bindings): void
    {
        $pdo->prepare($sql)->execute($bindings);
    }
}
