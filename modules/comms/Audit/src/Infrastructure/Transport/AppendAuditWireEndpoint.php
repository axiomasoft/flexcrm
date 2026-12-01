<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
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
use FlexCrm\Modules\Audit\Application\Actions\AppendEncryptedAuditRecordAction;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditEncryptionPolicy;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditNetworkFingerprint;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditWireAdmission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class AppendAuditWireEndpoint
{
    public const string PATH = '/internal/v1/comms/append-audit-record';

    public function __construct(
        private AuditWireAdmission $admission,
        private ConnectionInterface $db,
        private AppendAuditRecordAction $append,
        private AuditNetworkFingerprint $fingerprint,
        private AuditEncryptionPolicy $policy,
        private AppendEncryptedAuditRecordAction $encrypted,
    ) {}

    public function __invoke(Request $request): Response
    {
        $deadline = hrtime(true) + 50_000_000;
        if (strlen($request->getContent()) > 65536) {
            return response()->json(['code' => 'audit_request_too_large'], 413);
        }
        $protocol = new WireProtocol(new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire'))));
        $prepared = null;
        $authorizer = new class($this->admission, function (WireCall $call, ScopeContext $scope, AuthzSnapshot $snapshot)
            use ($deadline, &$prepared): void {
            $prepared = $this->prepareAppend($call, $scope, $snapshot, $deadline);
        }) implements AuthorizerInterface {
            public function __construct(private readonly AuditWireAdmission $admission, private readonly Closure $prepare) {}

            public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
            {
                $snapshot = $this->admission->authorize($call, $scope);
                ($this->prepare)($call, $scope, $snapshot);

                return $snapshot;
            }
        };
        $kernel = new WireKernel($protocol, $this->db, new WireCommandStore('audit', 'sys_audit_wire_commands', false),
            $authorizer, $this->admission, function (WireCall $call) use ($deadline): ScopeContext {
                $this->remaining($deadline);
                $scope = $this->admission->scopeFor($call);
                AuditScope::requireBound($scope);
                if ($scope->scopeMode->isSystem()) {
                    throw new WireError('audit_scope_denied', 403, 'Audit requires an admitted company context.');
                }
                $this->remaining($deadline);

                return $scope;
            });
        try {
            $result = $kernel->handle(new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent()),
                new WireOperation('comms.comms.append_audit_record', 'POST', self::PATH),
                function (WireCall $call, ConnectionInterface $db) use ($deadline, &$prepared): WireResult {
                    if ($prepared === null) {
                        throw new WireError('audit_scope_denied', 403, 'The audit record is unavailable.');
                    }
                    $this->pinDeadline($db, $call, $deadline);
                    $id = $prepared['replay'] ?? $this->append->appendPrepared($prepared['scope'], $prepared['row'], $prepared['hash']);
                    $this->pinDeadline($db, $call, $deadline);

                    return WireResult::applied((object) ['id' => $id]);
                });

            return new Response($result->body, $result->status, $result->headers);
        } catch (Throwable) {
            return response()->json(['code' => 'audit_wire_unavailable'], 503);
        }
    }

    /** @return array{scope: ScopeContext, hash: string, replay: string}|array{scope: ScopeContext, hash: string, row: array} */
    private function prepareAppend(WireCall $call, ScopeContext $scope, AuthzSnapshot $snapshot, int $deadline): array
    {
        $this->remaining($deadline);
        $identity = $call->context;
        $inputHash = hash('sha256', json_encode([$identity->issuerCell, $identity->actorId, $identity->activeRoleId,
            $call->inputHash->value], JSON_THROW_ON_ERROR));
        $prepared = ['scope' => $scope, 'hash' => $inputHash];
        $replay = $this->append->replay($scope, $call->operationId, $inputHash);
        if ($replay !== null) {
            return $prepared + ['replay' => $replay];
        }
        try {
            $input = (array) $call->payload();
            $network = $this->fingerprint->make($input['ip'] ?? null, $input['user_agent'] ?? null);
            $actor = ['type' => 'human', 'id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId] + $network;
            $subject = $this->policy->subject($scope, $input, $snapshot->policyEpoch);
            $row = $subject === null
                ? $this->append->prepare($scope, $input, $call->operationId, $actor, $call->traceparent)
                : $this->encrypted->prepare($scope, $input, $call->operationId, $subject, $actor, $call->traceparent, $inputHash,
                    hrtime(true) + min($this->remaining($deadline), $call->deadline->statementTimeoutMs()) * 1_000_000);
        } catch (InvalidArgumentException) {
            throw new WireError('invalid_audit_record', 422, 'Invalid audit record.');
        }

        return $prepared + ['row' => $row];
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
