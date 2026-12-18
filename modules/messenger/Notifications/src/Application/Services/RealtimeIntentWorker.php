<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeIntents;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use FlexCrm\Modules\Notifications\Contracts\RealtimeDeliveryLookup;
use FlexCrm\Modules\Notifications\Domain\RealtimeIntent;
use FlexCrm\Modules\Notifications\Domain\RealtimeRejected;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class RealtimeIntentWorker
{
    public const int DEFAULT_LIMIT = 1;

    public function __construct(
        private RealtimeIntents $intents,
        private RealtimeSessions $sessions,
        private RealtimeChannelNames $names,
        private RealtimeBroker $publisher,
        private ?LoggerInterface $logger = null,
    ) {}

    public function process(ScopeContext $scope, bool $notifications = false, bool $reconcile = false): bool
    {
        $intent = $this->intents->claim($scope, $notifications, $reconcile);
        if ($intent === null) {
            return false;
        }
        if ($intent->notification) {
            $decision = $this->intents->notificationDecision($scope, $intent);
            if ($decision['state'] === 'deferred') {
                return $this->intents->deferNotification($scope, $intent, new DateTimeImmutable($decision['nextAt']), $reconcile);
            }
            if ($reconcile) {
                try {
                    $accepted = $this->publisher instanceof RealtimeDeliveryLookup
                        && $this->publisher->acknowledged(
                            $intent->account, $intent->company, $intent->recipient, $intent->sourceEvent, $intent->event,
                        );
                } catch (Throwable) {
                    $accepted = false;
                }

                return $this->intents->finish($scope, $intent, $accepted ? 'sent' : 'uncertain');
            }
            if ($decision['state'] === 'revoked') {
                return $this->intents->finish($scope, $intent, 'revoked');
            }
            if ($decision['state'] !== 'ready') {
                return $this->intents->finish($scope, $intent, 'expired_stale');
            }
        } elseif (!$this->intents->canPublish($scope, $intent)) {
            return $this->intents->finish($scope, $intent, 'expired_stale');
        }

        try {
            $this->publish($intent);
            $state = 'sent';
        } catch (RealtimeRejected $error) {
            $this->logger?->warning('Realtime publish rejected by server.', ['error' => $error->getMessage()]);
            $state = $intent->delivery === 'clear' ? 'uncertain' : 'dead_letter';
        } catch (Throwable $error) {
            $this->logger?->error('Realtime publish failed.', ['error' => $error->getMessage()]);
            $state = 'uncertain';
        }

        return $this->intents->finish($scope, $intent, $state);
    }

    public function expireLeases(ScopeContext $scope): int
    {
        return $this->intents->expireLeases($scope);
    }

    private function publish(RealtimeIntent $intent): void
    {
        $channel = $this->channel($intent);
        if ($intent->delivery === 'clear') {
            $keys = $this->sessions->revoke($intent->account, $intent->recipient, $intent->sourceEvent);
            foreach ($keys as $key) {
                $this->publisher->terminate($key);
            }
            $this->publisher->publish([$channel], $intent->event, [
                'source_event_id' => $intent->sourceEvent, 'disposition' => 'clear',
            ]);

            return;
        }

        // All retried signals carry the original deduplication ID. Rotation carries an empty object.
        $metadata = $intent->event === 'comms.channel.rotated' ? [] : ['source_event_id' => $intent->sourceEvent];
        $this->publisher->publish([$channel], $intent->event, $metadata);
    }

    private function channel(RealtimeIntent $intent): string
    {
        if ($intent->space !== null && $intent->channel !== null && $intent->version !== null) {
            return 'private-'.$this->names->versioned($intent->account, $intent->space, $intent->channel, $intent->version);
        }
        if ($intent->delivery === 'channel_broadcast') {
            return 'private-'.$this->names->accountChannel($intent->account, 'company', $intent->company
                ?? throw new LogicException('Missing company for channel broadcast.'));
        }

        return 'private-'.$this->names->accountChannel($intent->account, 'user', $intent->recipient);
    }
}
