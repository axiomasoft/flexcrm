<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Messenger\MessengerAdmissionProof;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Actions\{ReadActionInboxAction, UpdateNotificationPreferenceAction, PreviewDeliveryPolicyAction, SendNotificationTestAction};
use FlexCrm\Modules\Notifications\Application\Dtos\{ReadActionInboxInput, PreviewDeliveryPolicyInput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgNotifications;
use JsonException;
use FlexCrm\Modules\Notifications\Application\Queries\ReadNotificationTestStatusQuery;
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
        private PreviewDeliveryPolicyAction $preview,
        private SendNotificationTestAction $sendTest,
        private ReadNotificationTestStatusQuery $testStatus,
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
        if ($request->query() !== []) {
            return $this->invalid();
        }

        return $this->matrixResponse($this->notifications->preferences($this->scope($request)));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        try {
            if ($request->has('changes')) {
                $scope = $this->preferenceAccess($request)->scope;
                $expected = $request->input('expectedVersion');
                $key = $request->header('Idempotency-Key');
                if (!is_string($expected) || !is_string($key) || !\Ramsey\Uuid\Uuid::isValid($key)
                    || ($request->hasHeader('If-Match') && $request->header('If-Match') !== $expected)) {
                    return $this->invalid();
                }
                $canonical = (new JcsCanonicalizer())->canonicalize($request->getContent(), zeroFloat: true);

                return $this->matrixResponse($this->update->matrix($scope, $request->input('changes'), $expected, $key, hash('sha256', $canonical)));
            }
            $this->update->handle($this->scope($request), $request->input('category'), $request->input('digest_mode'),
                $request->input('quiet_hours_json'));
        } catch (InvalidArgumentException|JsonException|\TypeError) {
            return $this->invalid();
        } catch (DomainProblem $problem) {
            return $this->json(['code' => $problem->legacyV1Code() ?? $problem->errorCode], $problem->httpStatus());
        }

        return $this->preferences($request);
    }

    public function previewPreferences(Request $request): JsonResponse
    {
        $access = $this->preferenceAccess($request);
        try {
            (new JcsCanonicalizer())->canonicalize($request->getContent(), zeroFloat: true);
            $input = new PreviewDeliveryPolicyInput(
                $request->input('channel'), $request->input('category'), $request->input('tzid'),
                $request->input('at'), $request->input('objectRef'), $request->input('preset'),
            );

            return $this->json($this->preview->handle($access, $input));
        } catch (InvalidArgumentException|JsonException|\TypeError) {
            return $this->invalid();
        } catch (DomainProblem $problem) {
            return $this->json(['code' => 'notification_target_unavailable'], $problem->httpStatus());
        }
    }

    public function testPreferences(Request $request): JsonResponse
    {
        $access = $this->preferenceAccess($request);
        try {
            $key = $request->header('Idempotency-Key');
            if (!is_string($key) || !\Ramsey\Uuid\Uuid::isValid($key)) {
                return $this->invalid();
            }
            $canonical = (new JcsCanonicalizer())->canonicalize($request->getContent(), zeroFloat: true);
            $result = $this->sendTest->handle($access, $request->json()->all(), $key, hash('sha256', $canonical));

            return $this->json($result, 202)->header('Location', '/api/v1/notifications/preferences/tests/'.$result['operationId']);
        } catch (InvalidArgumentException|JsonException|\TypeError) {
            return $this->invalid();
        } catch (DomainProblem $problem) {
            return $this->json(['code' => $problem->legacyV1Code() ?? $problem->errorCode], $problem->httpStatus());
        }
    }

    public function testStatus(Request $request, string $operationId): JsonResponse
    {
        $access = $this->preferenceAccess($request);
        $result = $this->testStatus->handle($access, $operationId);

        return $result === null ? $this->notFound() : $this->json($result);
    }

    private function matrixResponse(array $rows): JsonResponse
    {
        $version = PgNotifications::matrixVersion($rows);

        return $this->json(['items' => $rows, 'matrixVersion' => $version])->header('ETag', $version);
    }

    private function preferenceAccess(Request $request): MessengerAccess
    {
        return $this->inboxAccess($request, 'notifications.preferences.manage');
    }

    private function scope(Request $request): ScopeContext
    {
        if ($this->app->bound(MessengerAdmissionProof::class)) {
            return $this->preferenceAccess($request)->scope;
        }

        // The published authenticated-session route remains supported.
        abort_if($request->headers->has('Authorization'), 403);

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
