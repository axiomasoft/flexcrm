<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Infrastructure\{CommsRuntimeBindings, OutboundWebhookBindings};
use Illuminate\Support\ServiceProvider;

final class MessengerFeaturesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        CommsRuntimeBindings::register($app, ['ai' => (string) getenv('FLEXCRM_AI_WIRE_ORIGIN')]);
        $app->tag([
            \FlexCrm\Modules\Messenger\Infrastructure\Mcp\MessengerMcpToolContributor::class,
            \FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor::class,
        ], 'flexcrm.ai.mcp_tool_contributors');
        OutboundWebhookBindings::register($app);
    }

    public function boot(QueueRegistry $queue): void
    {
        OutboundWebhookBindings::registerQueue($this->app, $queue);
    }
}
