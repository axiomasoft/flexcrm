<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexChassis\Runtime\{QueueContextBoundary, QueueRegistry};
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficeExecutionScope, TariffEntitlementRestriction};
use FlexCrm\Modules\OfficeAiBridge\Application\{CurrentOfficeRun, OfficeRunAuthority, ProjectOfficeStream};
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Workspace\ChatTurn;

final readonly class DelegatedOfficeQueue
{
    public const TYPE = 'ai.office.resume';
    private const QUEUE = 'ai-office-bridge';

    public function __construct(
        private QueueRegistry $queue,
        private Factory $queues,
        private Encrypter $encryption,
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private OfficeRunAuthority $authority,
        private RunDelegations $delegations,
        private CurrentOfficeRun $current,
    ) {}

    public function dispatch(string $runId, int $ttl = 900, int $uses = 1): void
    {
        $principal = $this->scope->current();
        $this->tariffs->assert($principal, $principal->context);
        if (!Str::isUuid($runId) || $this->authority->runtime($principal, $runId)->runId !== $runId) {
            throw new AccessDeniedHttpException('office_run_forbidden');
        }
        $raw = $this->delegations->issue($principal, $runId, 'chat', $ttl, $uses);
        $envelope = $this->queue->seal(self::TYPE, [
            'account' => $principal->scope->accountId,
            'company' => $principal->context->tenantId,
            'run' => $runId,
            'credential' => $this->encryption->encrypt(base64_encode($raw), false),
        ]);

        $this->queues->connection('office-redis')->pushRaw(json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => self::TYPE,
            'job' => QueueContextBoundary::JOB,
            'data' => ['envelope' => $envelope],
            'maxTries' => $uses,
        ], JSON_THROW_ON_ERROR), self::QUEUE);
    }

    public function handle(array $payload): void
    {
        foreach (['account', 'company', 'run', 'credential'] as $key) {
            if (!is_string($payload[$key] ?? null)) {
                throw new AccessDeniedHttpException('office_delegation_invalid');
            }
        }
        $principal = $this->authority->forWorker($payload['account'], $payload['company'], $payload['run']);
        if ($principal === null || $principal->scope->accountId !== $payload['account']
            || $principal->context->tenantId !== $payload['company']) {
            throw new AccessDeniedHttpException('office_delegation_forbidden');
        }
        $this->tariffs->assert($principal, $principal->context);
        $secret = base64_decode($this->encryption->decrypt($payload['credential'], false), true);
        if ($secret === false || strlen($secret) !== 32) {
            throw new AccessDeniedHttpException('office_delegation_invalid');
        }
        $this->scope->run($principal, function () use ($principal, $payload, $secret): void {
            $run = $this->authority->runtime($principal, $payload['run']);
            if ($run->runId !== $payload['run']) {
                throw new AccessDeniedHttpException('office_run_scope_mismatch');
            }
            $event = null;
            $result = $this->delegations->consume($principal, $run->runId, $secret, function (Connection $db) use ($principal, $run, &$event): void {
                $changed = $db->update(<<<'SQL'
                    UPDATE ai.ai_agent_runs_overlay SET status = 'waiting_user_reauth_delegation'
                    WHERE company_id = ? AND session_id = ? AND run_id = ?
                    AND status NOT IN ('completed', 'rejected', 'cancelled', 'waiting_user_reauth_delegation')
                    SQL, [$principal->context->tenantId, $run->sessionId, $run->runId]);
                if ($changed === 1) {
                    $event = app(StreamEvents::class)->append($db, $principal->context->tenantId, $run->sessionId,
                        $run->runId, 'waiting_user_reauth_delegation', []);
                }
            });
            if ($result === 'expired') {
                if ($event !== null) {
                    app(ProjectOfficeStream::class)->publish($principal->scope->accountId, $run->sessionId, $event);
                }
                return;
            }
            if ($result !== 'accepted') {
                throw new AccessDeniedHttpException('office_delegation_forbidden');
            }
            $this->current->within($run, static function () use ($principal, $run): void {
                app(ChatTurn::class)->execute($principal->context, $run->runId, app(LlmPort::class));
            });
        });
    }
}
