<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use FlexCrm\Modules\Messenger\Tests\Support\MessengerApplication;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\NotificationSchema;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/Messenger/tests/Support/MessengerApplication.php';

final class NotificationSchemaTest extends TestCase
{
    public function testInboxAndPreferencePoliciesForceRlsOnTheNotificationsTables(): void
    {
        $app = MessengerApplication::boot();
        require_once dirname(__DIR__, 2).'/src/Infrastructure/Repositories/NotificationSchema.php';
        self::assertSame(
            dirname(__DIR__, 2).'/src/Infrastructure/Repositories/NotificationSchema.php',
            (new \ReflectionClass(NotificationSchema::class))->getFileName(),
        );
        $connection = $app->make('db')->connection('pgsql');
        $plan = $connection->pretend(static fn () => (new NotificationSchema())->install());
        $sql = implode("\n", array_column($plan, 'query'));

        self::assertStringContainsString('CREATE FUNCTION notifications.can_subscribe_realtime_scope_v1', $sql);
        self::assertStringNotContainsString('ON SCHEMA audit', $sql);
        self::assertStringContainsString('ALTER FUNCTION notifications.can_subscribe_realtime_scope_v1(text, uuid) OWNER TO org_tree_reader', $sql);
        $app->make('config')->set('provisioning.staging_database', $connection->getDatabaseName());
        $stage = $connection->pretend(static fn () => (new NotificationSchema())->install());
        $stageSql = implode("\n", array_column($stage, 'query'));
        self::assertStringContainsString('GRANT EXECUTE ON FUNCTION notifications.can_subscribe_realtime_scope_v1(text, uuid) TO messenger_runtime', $stageSql);
        self::assertStringNotContainsString('ALTER FUNCTION notifications.can_subscribe_realtime_scope_v1', $stageSql);

        foreach (['ntf_notifications', 'ntf_preferences'] as $table) {
            self::assertStringContainsString(
                "ALTER TABLE notifications.{$table} ENABLE ROW LEVEL SECURITY",
                $sql,
            );
            self::assertStringContainsString(
                "ALTER TABLE notifications.{$table} FORCE ROW LEVEL SECURITY",
                $sql,
            );
            self::assertStringContainsString(
                "REVOKE ALL ON notifications.{$table} FROM PUBLIC, messenger_runtime, messenger_worker",
                $sql,
            );
            self::assertStringNotContainsString("ALTER TABLE audit.{$table}", $sql);
        }

        self::assertStringContainsString('CREATE POLICY ntf_inbox_read ON notifications.ntf_notifications FOR SELECT TO messenger_runtime USING', $sql);
        self::assertStringContainsString('recipient_id = (SELECT NULLIF(pg_catalog.current_setting(\'flexcrm.actor_id\', true), \'\')::uuid)', $sql);
        self::assertStringContainsString('CREATE POLICY ntf_preferences_read ON notifications.ntf_preferences FOR SELECT TO messenger_runtime USING', $sql);
        self::assertStringContainsString('user_id = (SELECT NULLIF(pg_catalog.current_setting(\'flexcrm.actor_id\', true), \'\')::uuid)', $sql);
        self::assertStringContainsString('EXCEPTION WHEN unique_violation THEN', $sql);
        self::assertStringContainsString('IF notifications.dispatch_notification_v1(', $sql);
        self::assertMatchesRegularExpression('/suppressed AS \(\s+SELECT DISTINCT ON \(recipient, source\) fresh\.\*/', $sql);
    }
}
