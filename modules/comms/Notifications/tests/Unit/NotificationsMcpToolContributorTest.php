<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor;
use PHPUnit\Framework\TestCase;

final class NotificationsMcpToolContributorTest extends TestCase
{
    public function testOnlyCanonicalSelfServiceToolsAreContributed(): void
    {
        $tools = (new NotificationsMcpToolContributor())();
        self::assertSame(['ntf.list_notifications', 'ntf.mark_read', 'ntf.update_preferences'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertFalse($tool['requires_confirmation']);
            self::assertArrayNotHasKey('recipient_id', $tool['input_schema']['properties']);
            self::assertArrayNotHasKey('actor_id', $tool['input_schema']['properties']);
        }
    }
}
