<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Presentation\Http;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Infrastructure\Ai\FlexCrmDocumentChatService;
use FlexCrm\Modules\Collab\Infrastructure\Ai\LocalDocumentChatLlm;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * REST surface for personal, document-scoped Vaulter AI chat threads.
 * Enforces S04 (LLM call executes outside DB transactions) and S05 (user turn persisted before LLM call).
 */
final readonly class DocumentAiChatController
{
    private FlexCrmDocumentChatService $chat;

    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
    ) {
        $this->chat = new FlexCrmDocumentChatService(new LocalDocumentChatLlm());
    }

    public function providers(Request $request, string $id): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: false);
        $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request): void {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);
        });

        return $this->json(['providers' => $this->chat->providers()]);
    }

    public function index(Request $request, string $id): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: false);
        $state = $request->query('state');
        $cursor = $request->query('cursor');
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $state, $cursor): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->listSessions(
                $db,
                (string) $actor->scope->scopeId,
                (string) $actor->scope->actorId,
                $id,
                is_string($state) ? $state : null,
                is_string($cursor) ? $cursor : null,
                (int) $request->query('limit', FlexCrmDocumentChatService::PAGE_SIZE),
            );
        });

        return $this->json($data);
    }

    public function open(Request $request, string $id): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->openSession($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $body);
        });

        return $this->json($data, 201);
    }

    public function show(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: false);
        $before = $request->query('before');
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $before): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->showSession(
                $db,
                (string) $actor->scope->scopeId,
                (string) $actor->scope->actorId,
                $id,
                $session,
                is_string($before) ? $before : null,
            );
        });

        return $this->json($data);
    }

    public function update(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->updateSession($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, $body);
        });

        return $this->json($data);
    }

    public function archive(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->setState($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, 'archived');
        });

        return $this->json($data);
    }

    public function unarchive(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->setState($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, 'active');
        });

        return $this->json($data);
    }

    public function destroy(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->deleteSession($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session);
        });

        return $this->json($data);
    }

    public function rulesIndex(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: false);
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return ['rules' => $this->chat->listRules($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session)];
        });

        return $this->json($data);
    }

    public function rulesStore(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->addRule(
                $db,
                (string) $actor->scope->scopeId,
                (string) $actor->scope->actorId,
                $id,
                $session,
                (string) ($body['body'] ?? ''),
                ! array_key_exists('pinned', $body) || (bool) $body['pinned'],
            );
        });

        return $this->json($data, 201);
    }

    public function rulesUpdate(Request $request, string $id, string $session, string $rule): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $rule, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->updateRule(
                $db,
                (string) $actor->scope->scopeId,
                (string) $actor->scope->actorId,
                $id,
                $session,
                $rule,
                isset($body['body']) && is_string($body['body']) ? $body['body'] : null,
                array_key_exists('pinned', $body) ? (bool) $body['pinned'] : null,
            );
        });

        return $this->json($data);
    }

    public function rulesDestroy(Request $request, string $id, string $session, string $rule): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $rule): void {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);
            $this->chat->deleteRule($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, $rule);
        });

        return $this->json(['deleted' => true]);
    }

    public function postMessage(Request $request, string $id, string $session): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();

        // TX 1 (S05): Persist user turn intent and snapshot context before calling LLM.
        [$connection, $prepared] = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return [$db, $this->chat->persistUserTurn($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, $body)];
        });

        if (($prepared['duplicate'] ?? false) === true) {
            return $this->json($prepared);
        }

        // S04: Invoke LLM strictly outside any database transaction.
        $reply = $this->chat->generateReply($connection, $prepared);
        if (!$actor->can(FilesDrivePrincipal::WRITE)) {
            throw new AccessDeniedHttpException();
        }

        // TX 2: Persist assistant message, proposal, usage, and summary compaction.
        $assistant = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $reply): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->persistAssistantTurn($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, $reply);
        });

        return $this->json([
            'session_id' => $session,
            'user_message_id' => $prepared['message_id'],
            'assistant' => $assistant,
        ], 201);
    }

    public function confirmProposal(Request $request, string $id, string $session, string $proposal): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $body = $request->json()->all();
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $proposal, $body): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->confirmProposal(
                $db,
                (string) $actor->scope->scopeId,
                (string) $actor->scope->actorId,
                $id,
                $session,
                $proposal,
                $body['update_sha256'],
            );
        });

        return $this->json($data);
    }

    public function rejectProposal(Request $request, string $id, string $session, string $proposal): JsonResponse
    {
        [$actor, $drive] = $this->authorize($request, $id, write: true);
        $data = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $id, $request, $session, $proposal): array {
            $this->assertDocumentVisible($db, $actor, $drive, $id, $request);

            return $this->chat->rejectProposal($db, (string) $actor->scope->scopeId, (string) $actor->scope->actorId, $id, $session, $proposal);
        });

        return $this->json($data);
    }

    /** @return array{0: FilesDrivePrincipal, 1: string} */
    private function authorize(Request $request, string $id, bool $write): array
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $needed = $write ? FilesDrivePrincipal::WRITE : FilesDrivePrincipal::READ;
        if (! $actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || ! $actor->can($needed) || $scope->actorId === null) {
            throw new AccessDeniedHttpException();
        }
        $drive = $this->pages->driveOf($actor, $id);

        return [$actor, $drive];
    }

    private function assertDocumentVisible(Connection $db, FilesDrivePrincipal $actor, string $drive, string $id, Request $request): void
    {
        [$node] = $this->inspector->visible($db, $actor, $drive, [$id], $request);
        if (($node['kind'] ?? null) !== 'document' || !($node['abilities']['edit'] ?? false)
            || !$db->table('files.v_documents')->where('tenant_id', $actor->scope->scopeId)
                ->where('node_id', $id)->where('type', 'vaulter/rich-text')->exists()) {
            throw new NotFoundHttpException();
        }
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
