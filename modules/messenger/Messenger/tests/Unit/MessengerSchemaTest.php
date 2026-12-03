<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexCrm\Modules\Messenger\Infrastructure\Repositories\MessengerSchema;
use FlexCrm\Modules\Messenger\Tests\Support\MessengerApplication;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/MessengerApplication.php';

final class MessengerSchemaTest extends TestCase
{
    public function testRlsUsesCommandSpecificPoliciesAndScalarGucSubqueries(): void
    {
        $app = MessengerApplication::boot();
        $connection = $app->make('db')->connection('pgsql');
        $plan = $connection->pretend(static fn () => (new MessengerSchema)->create());
        $sql = implode("\n", array_column($plan, 'query'));

        foreach ([
            'channel_scopes', 'channel_company_grants', 'member_watermarks', 'thread_subscriptions', 'omnichannel_bindings',
            'omnichannel_delivery_log', 'search_index', 'retention_policies', 'attachment_intents',
        ] as $table) {
            self::assertStringContainsString('ALTER TABLE messenger.msg_'.$table.' ENABLE ROW LEVEL SECURITY', $sql);
            self::assertStringContainsString('ALTER TABLE messenger.msg_'.$table.' FORCE ROW LEVEL SECURITY', $sql);
        }

        self::assertStringContainsString('messenger.msg_omnichannel_delivery_log FOR UPDATE TO messenger_worker', $sql);
        self::assertStringContainsString("CHECK (message_kind IN ('external_inbound','external_reply','template_reply'))", $sql);
        self::assertStringContainsString('body_normalized ext.gin_trgm_ops', $sql);
        self::assertStringContainsString("ANY ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''))::uuid[])", $sql);
        self::assertDoesNotMatchRegularExpression('/CREATE POLICY[^;\n]+ FOR ALL/', $sql);
        self::assertDoesNotMatchRegularExpression('/ALTER TABLE (?:messenger\.)?chatom_/', $sql);
    }
}
