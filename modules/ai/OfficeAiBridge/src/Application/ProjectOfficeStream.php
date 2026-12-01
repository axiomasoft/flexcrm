<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application;

use FlexCrm\Modules\AgentRuntime\Application\Services\PiiMaskingGateway;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\EchoLeakOutputSanitizer;
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficeExecutionScope;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\{OfficeTransactions, ReverbOfficeStream, StreamEvents};
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;

final readonly class ProjectOfficeStream
{
    public function __construct(
        private OfficeExecutionScope $scope,
        private OfficeRunAuthority $authority,
        private ChatWorkspace $chat,
        private PiiMaskingGateway $pii,
        private EchoLeakOutputSanitizer $sanitizer,
        private OfficeTransactions $transactions,
        private StreamEvents $events,
        private ReverbOfficeStream $stream,
    ) {}

    public function project(string $session): void
    {
        $principal = $this->scope->current();
        if (!$this->authority->mayReadSession($principal, $session)) {
            throw new AccessDeniedHttpException('office_session_forbidden');
        }
        $cursor = $this->events->sourceCursor($session);
        // ChatWorkspace decrypts only the events visible through live resource ACLs.
        foreach ($this->chat->events($principal->context, $session, $cursor) as $event) {
            $runId = $event['data']['run_id'] ?? null;
            if (!is_string($runId) || !Str::isUuid($runId)) {
                continue;
            }
            $run = $this->authority->runtime($principal, $runId);
            if ($run->sessionId !== $session || $run->runId !== $runId) {
                throw new AccessDeniedHttpException('office_run_scope_mismatch');
            }
            // Only metered LLM text from the host decorator is eligible for progress fan-out.
            $payload = [];
            if (in_array($event['type'], ['assistant.delta', 'assistant.completed'], true) && is_string($event['data']['text'] ?? null)) {
                $payload['text'] = $this->pii->maskStructured($run, $this->sanitizer->sanitize($event['data']['text']));
            }
            $row = $this->transactions->run($this->transactions->connection(), fn (Connection $db) => $this->events->append(
                $db, $principal->context->tenantId, $session, $runId, $event['type'], $payload, $event['seq'],
            ));
            if ($row !== null) {
                $this->publish($principal->scope->accountId, $session, $row);
            }
        }
    }

    public function publish(string $account, string $session, object $row): void
    {
        try {
            $this->stream->publish($account, $session, StreamEvents::frame($row));
        } catch (\Throwable) {
            // The durable cursor still serves this frame if realtime delivery fails.
            logger()->warning('office_ai_realtime_delivery_failed');
        }
    }
}
