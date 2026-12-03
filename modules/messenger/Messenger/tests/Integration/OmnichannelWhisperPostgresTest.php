<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

#[Group('postgres')]
final class OmnichannelWhisperPostgresTest extends ServiceComponentTestCase
{
    public function testDeliveryLogRejectsCanonicalAndContentWhisperKinds(): void
    {
        $pdo = $this->runtimeConnection()->getPdo();
        $pdo->beginTransaction();
        try {
            $scope = $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true), pg_catalog.set_config('flexcrm.actor_id', ?, true),
                pg_catalog.set_config('flexcrm.active_role_id', ?, true)");
            $scope->execute([Fixture::ACCOUNT, Fixture::COMPANY_A, '{'.Fixture::COMPANY_A.'}', Fixture::ACTOR, Fixture::ROLE]);
            $channel = (string) Uuid::uuid7();
            $binding = (string) Uuid::uuid7();
            $pdo->prepare("INSERT INTO messenger.chatom_omni_channels (id, type, created_by_type, created_by_id)
                VALUES (?, 'omnichannel', 'user', ?)")->execute([$channel, Fixture::ACTOR]);
            $pdo->prepare("INSERT INTO messenger.msg_omnichannel_bindings
                (id, company_id, chatom_channel_id, provider, connector_account_id, external_thread_id, external_sender_handle, session_policy)
                VALUES (?, ?, ?, 'webchat', ?, ?, 'visitor', 'webchat')")->execute([$binding, Fixture::COMPANY_A, $channel, $binding, $binding]);

            foreach (['internal_whisper', 'omni.internal_whisper'] as $kind) {
                $pdo->exec('SAVEPOINT forbidden_kind');
                try {
                    $pdo->prepare("INSERT INTO messenger.msg_omnichannel_delivery_log
                        (company_id, binding_id, direction, message_kind, provider, external_idempotency_key)
                        VALUES (?, ?, 'outbound', ?, 'webchat', ?)")->execute([Fixture::COMPANY_A, $binding, $kind, $binding]);
                    self::fail('The delivery log accepted a whisper.');
                } catch (PDOException $failure) {
                    self::assertSame('23514', $failure->getCode());
                    $pdo->exec('ROLLBACK TO SAVEPOINT forbidden_kind');
                }
            }

            $count = $pdo->prepare('SELECT count(*) FROM messenger.msg_omnichannel_delivery_log WHERE binding_id = ?');
            $count->execute([$binding]);
            self::assertSame(0, (int) $count->fetchColumn());
        } finally {
            $pdo->rollBack();
        }
    }
}
