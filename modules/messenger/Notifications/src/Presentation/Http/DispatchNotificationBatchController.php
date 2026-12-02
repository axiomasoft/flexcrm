<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationBatchWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** HTTP controller delegating signed internal notification batch RPCs to Infrastructure wire handling. */
final readonly class DispatchNotificationBatchController
{
    public const string PATH = '/internal/v1/comms/dispatch-notification-batch';

    public function __construct(
        private NotificationBatchWireEndpoint $endpoint,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (strlen($request->getContent()) > 262144) {
            return response()->json(['code' => 'notification_batch_too_large'], 413);
        }
        try {
            $result = $this->endpoint->handle($request->method(), self::PATH, $request->headers->all(), $request->getContent());

            return new Response($result['body'], $result['status'], $result['headers']);
        } catch (Throwable $error) {
            report($error);

            return response()->json(['code' => 'notification_dispatch_unavailable'], 503);
        }
    }
}
