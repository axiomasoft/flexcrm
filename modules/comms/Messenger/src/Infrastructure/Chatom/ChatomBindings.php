<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\TenantContext;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use Illuminate\Contracts\Foundation\Application;

final class ChatomBindings
{
    public static function register(Application $app): void
    {
        Plugins::add($app, FlexCrmMessengerPlugin::class);
        $app->singleton(ChatGateway::class, ChatomGateway::class);
        $app->bind(TenantContext::class, FlexCrmChatomTenantContext::class);
        $app->bind(AgentReplyPruner::class, DeferCoreAgentReplyPruner::class);
    }
}
