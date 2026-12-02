<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Wire;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationWireAdmission;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Signed Wire RPC controller for POST /internal/v1/notifications/dispatch-batch
 * (messenger.notifications.dispatch_batch), idempotent by (source_event_id, recipient_id).
 */
final readonly class NotificationDispatchWireController
{
    public const string PATH = '/internal/v1/notifications/dispatch-batch';
    public const string OPERATION = 'messenger.notifications.dispatch_batch';

    /** @var list<string> */
    private const array ALLOWED_CALLERS = ['crm', 'files', 'feed', 'central', 'comms'];

    public function __construct(
        private DatabaseManager $database,
        private NotificationProcessScope $scope,
        private NotificationWireAdmission $admission,
        private NotificationEventStore $store,
        private DispatchNotificationBatchHandler $dispatch,
        private ?WireProtocol $protocol = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (strlen($request->getContent()) > 262144) {
            return response()->json(['code' => 'notification_batch_too_large'], 413);
        }

        try {
            $result = $this->handle(
                $request->method(),
                self::PATH,
                $request->headers->all(),
                $request->getContent(),
            );

            return new Response($result['body'], $result['status'], $result['headers']);
        } catch (Throwable $error) {
            if (function_exists('report')) {
                report($error);
            }

            return response()->json(['code' => 'notification_dispatch_unavailable'], 503);
        }
    }

    /**
     * @param array<string, list<string|null>|string> $headers
     * @return array{status: int, body: string, headers: array<string, string|list<string>>}
     */
    public function handle(string $method, string $path, array $headers, string $body): array
    {
        $protocol = $this->protocol ?? new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'messenger',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai', 'comms'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire'))),
        );

        $kernel = new WireKernel(
            $protocol,
            $this->database->connection('pgsql'),
            new WireCommandStore('messenger', 'msg_wire_commands', false),
            $this->admission,
            $this->admission,
            function (WireCall $call) {
                if (!in_array($call->context->issuerCell, self::ALLOWED_CALLERS, true)) {
                    throw new WireError('notification_caller_denied', 403, 'Caller cell is not authorized.');
                }

                return $this->scope->wire($call);
            },
        );

        $response = $kernel->handle(
            new WireRequest($method, $path, $headers, $body),
            new WireOperation(self::OPERATION, 'POST', $path),
            function (WireCall $call): WireResult {
                $items = $call->payload()->items ?? null;
                if (!is_array($items) || count($items) > 50) {
                    throw new WireError('invalid_notification_batch', 422, 'Invalid notification batch.');
                }

                try {
                    $workerScope = $this->scope->worker($call->context->companyId);
                    $accepted = 0;
                    $this->store->batch($workerScope, function () use ($call, $items, &$accepted): void {
                        $accepted = $this->dispatch->handle($call->context->companyId, $items);
                    });
                } catch (InvalidArgumentException) {
                    throw new WireError('invalid_notification_batch', 422, 'Invalid notification batch.');
                }

                return WireResult::applied((object) ['accepted' => $accepted]);
            },
        );

        return ['status' => $response->status, 'body' => $response->body, 'headers' => $response->headers];
    }
}
