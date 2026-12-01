<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/** Infrastructure Wire endpoint verifying signed notification batch RPCs before invoking Application handler. */
final readonly class NotificationBatchWireEndpoint
{
    public function __construct(
        private DatabaseManager $database,
        private NotificationProcessScope $scope,
        private NotificationWireAdmission $admission,
        private DispatchNotificationBatchHandler $dispatch,
    ) {}

    /**
     * @param array<string, list<string|null>|string> $headers
     * @return array{status: int, body: string, headers: array<string, string|list<string>>}
     */
    public function handle(string $method, string $path, array $headers, string $body): array
    {
        $protocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'))),
        );
        $kernel = new WireKernel(
            $protocol,
            $this->database->connection('pgsql'),
            new WireCommandStore('audit', 'sys_audit_wire_commands', false),
            $this->admission,
            $this->admission,
            $this->scope->wire(...),
        );
        $response = $kernel->handle(
            new WireRequest($method, $path, $headers, $body),
            new WireOperation('comms.comms.dispatch_notification_batch', 'POST', $path),
            function (WireCall $call): WireResult {
                $items = $call->payload()->items ?? null;
                if (!is_array($items)) {
                    throw new WireError('invalid_notification_batch', 422, 'Invalid notification batch.');
                }
                try {
                    $accepted = $this->dispatch->handle($call->context->companyId, $items);
                } catch (InvalidArgumentException) {
                    throw new WireError('invalid_notification_batch', 422, 'Invalid notification batch.');
                }

                return WireResult::applied((object) ['accepted' => $accepted]);
            },
        );

        return ['status' => $response->status, 'body' => $response->body, 'headers' => $response->headers];
    }
}
