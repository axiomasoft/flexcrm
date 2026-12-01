<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Kernel\Scope\ScopeContext;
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
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditWireAdmission;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditNetworkFingerprint;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class AppendAuditWireEndpoint
{
    public const string PATH = '/internal/v1/comms/append-audit-record';

    public function __construct(
        private Container $container,
        private ConnectionInterface $db,
        private AppendAuditRecordAction $append,
        private AuditNetworkFingerprint $fingerprint,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (strlen($request->getContent()) > 65536) {
            return response()->json(['code' => 'audit_request_too_large'], 413);
        }
        if (!$this->container->bound(AuditWireAdmission::class)) {
            return response()->json(['code' => 'audit_wire_admission_unavailable'], 503);
        }
        $admission = $this->container->make(AuditWireAdmission::class);
        $protocol = new WireProtocol(new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'))));
        $scope = null;
        $network = [];
        $deadline = null;
        $kernel = new WireKernel($protocol, $this->db, new WireCommandStore('audit', 'sys_audit_wire_commands', false),
            $admission, $admission, function (WireCall $call) use ($admission, &$scope, &$network, &$deadline): ScopeContext {
                $deadline ??= hrtime(true) + 50_000_000;
                $scope = $admission->scopeFor($call);
                AuditScope::requireBound($scope);
                if ($scope->scopeMode->isSystem()) {
                    throw new WireError('audit_scope_denied', 403, 'Audit requires an admitted company context.');
                }
                $input = $call->payload();
                $network = $this->fingerprint->make($input->ip ?? null, $input->user_agent ?? null);
                $this->remaining($deadline);

                return $scope;
            });
        try {
            $result = $kernel->handle(new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent()),
                new WireOperation('comms.comms.append_audit_record', 'POST', self::PATH),
                function (WireCall $call, ConnectionInterface $db) use (&$scope, &$network, &$deadline): WireResult {
                    if ($scope === null || $deadline === null) {
                        throw new WireError('audit_scope_denied', 403, 'Audit scope is unavailable.');
                    }
                    $this->pinDeadline($db, $call, $deadline);
                    try {
                        $payload = (array) $call->payload();
                        $actorType = $payload['actor_type'] ?? 'human';
                        if (!is_string($actorType) || !in_array($actorType, ['human', 'user', 'ai_agent', 'service'], true)) {
                            throw new InvalidArgumentException('Unsupported audit wire actor type.');
                        }
                        $id = $this->append->handle($scope, $payload, $call->operationId, [
                            'type' => $actorType, 'id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId,
                        ] + $network, $call->traceparent);
                    } catch (InvalidArgumentException) {
                        throw new WireError('invalid_audit_record', 422, 'Invalid audit record.');
                    }
                    $this->pinDeadline($db, $call, $deadline);

                    return WireResult::applied((object) ['id' => $id]);
                });

            return new Response($result->body, $result->status, $result->headers);
        } catch (Throwable) {
            return response()->json(['code' => 'audit_wire_unavailable'], 503);
        }
    }

    private function pinDeadline(ConnectionInterface $db, WireCall $call, int $deadline): void
    {
        $timeout = min($this->remaining($deadline), $call->deadline->statementTimeoutMs());
        if (!$db->statement('SET LOCAL statement_timeout = '.$timeout)) {
            throw new WireError('audit_deadline_unavailable', 503, 'Unable to enforce audit deadline.', true);
        }
    }

    private function remaining(int $deadline): int
    {
        $ms = intdiv($deadline - hrtime(true), 1_000_000);
        if ($ms < 1) {
            throw new WireError('audit_deadline_exceeded', 504, 'Audit append processing deadline exceeded.', true);
        }

        return $ms;
    }
}
