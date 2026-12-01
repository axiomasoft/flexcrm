<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Actions\UpdateNotificationPreferenceAction;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final readonly class NotificationController
{
    public function __construct(
        private RealtimePrincipalResolver $principals,
        private Notifications $notifications,
        private UpdateNotificationPreferenceAction $update,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $before = $request->query('after_id');
        try {
            $cursor = $before === null ? null : NotificationInput::uuid($before);
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        $unread = filter_var($request->query('unread_only', 'false'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($unread === null) {
            return $this->invalid();
        }

        return $this->json($this->notifications->inbox($this->scope($request), $cursor, $unread));
    }

    public function read(Request $request, string $id): JsonResponse
    {
        try {
            $id = NotificationInput::uuid($id);
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        return $this->json(['updated' => $this->notifications->markRead($this->scope($request), $id)]);
    }

    public function readAll(Request $request): JsonResponse
    {
        return $this->json(['updated' => $this->notifications->markRead($this->scope($request), null)]);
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
