<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Messenger\MessengerAdmissionProof;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Actions\{ReadActionInboxAction, UpdateNotificationPreferenceAction};
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final readonly class NotificationController
{
    public function __construct(
        private RealtimePrincipalResolver $principals,
        private Notifications $notifications,
        private UpdateNotificationPreferenceAction $update,
        private ReadActionInboxAction $inbox,
        private Application $app,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $access = $this->inboxAccess($request, 'notifications.inbox.view');
        try {
            $input = new ReadActionInboxInput(
                $request->query('after_id'), $request->query('unread_only', 'false'),
                $request->query('source'), $request->query('category'),
            );
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        return $this->json($this->inbox->execute($access, $input));
    }

    public function open(Request $request, string $id): JsonResponse
    {
        $access = $this->inboxAccess($request, 'notifications.inbox.view');
        try {
            $id = NotificationInput::uuid($id);
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }
        $item = $this->inbox->open($access, $id);

        return $item === null ? $this->notFound() : $this->json($item);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $access = $this->inboxAccess($request, 'notifications.inbox.manage');
        try {
            $id = NotificationInput::uuid($id);
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }
        $count = $this->notifications->markInboxRead($access->scope, $id);

        return $count === null ? $this->notFound() : $this->json(['updated' => $count]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $access = $this->inboxAccess($request, 'notifications.inbox.manage');

        return $this->json(['updated' => $this->notifications->markInboxRead($access->scope, null)]);
    }

    private function inboxAccess(Request $request, string $permission): MessengerAccess
    {
        $access = $request->attributes->get(MessengerAccess::class);
        abort_unless($access instanceof MessengerAccess, 403);
        if ($this->app->bound(MessengerAdmissionProof::class)) {
            abort_unless($this->app->make(MessengerAdmissionProof::class)->access === $access, 403);
        } else {
            // Existing realtime and authenticated session admission are independent from SPA proof.
            abort_unless($this->principals->resolve($request)?->scope === $access->scope, 403);
        }

        $access->require($permission);

        return $access;
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['code' => 'notification_not_found'], 404);
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->json(['items' => $this->notifications->preferences($this->scope($request))]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        try {
            $this->update->handle($this->scope($request), $request->input('category'), $request->input('digest_mode'),
                $request->input('quiet_hours_json'));
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        return $this->preferences($request);
    }

    private function scope(Request $request): ScopeContext
    {
        return $this->principals->resolve($request)?->scope ?? abort(403);
    }

    private function invalid(): JsonResponse
    {
        return $this->json(['code' => 'invalid_notification_input'], 422);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
