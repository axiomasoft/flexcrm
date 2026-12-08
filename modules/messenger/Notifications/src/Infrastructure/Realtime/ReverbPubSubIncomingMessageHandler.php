<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use Laravel\Reverb\Application;
use Laravel\Reverb\Protocols\Pusher\MetricsHandler;
use Laravel\Reverb\Protocols\Pusher\MetricType;
use Laravel\Reverb\Protocols\Pusher\PendingMetric;
use Laravel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;

final class ReverbPubSubIncomingMessageHandler extends PusherPubSubIncomingMessageHandler
{
    public function handle(string $payload): void
    {
        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $type = $event['type'] ?? null;

        if (array_key_exists('application', $event) || in_array($type, ['message', 'terminate'], true)) {
            parent::handle($payload);

            return;
        }

        // Reverb 1.14 puts the application inside PendingMetric. Keyed replies carry only the result.
        $this->processEventListeners($event);
        if ($type === 'metrics') {
            app(MetricsHandler::class)->publish(unserialize($event['payload'], [
                'allowed_classes' => [Application::class, PendingMetric::class, MetricType::class],
            ]));
        }
    }
}
