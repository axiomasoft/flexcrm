<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Presentation;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AgentRuntime\Application\AnalyzeSmeta421PrWireHandler;
use FlexCrm\Modules\AgentRuntime\Application\ProposeSmetaRepairWireHandler;
use FlexCrm\Modules\AgentRuntime\Contracts\SmetaHostGateway;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class SmetaWireController
{
    public const ANALYZE = '/internal/v1/construction-ai/analyze-smeta-421pr';
    public const VERIFY_MOUNT = '/internal/v1/knowkit/catalogs/verify-mount';
    public const PROPOSE = '/internal/v1/construction-ai/propose-smeta-repair';

    public function __construct(
        private WireProtocol $wire,
        private ConnectionHygiene $connections,
        private Container $container,
        private RedisManager $redis,
    ) {}

    public function analyze(Request $request, AnalyzeSmeta421PrWireHandler $handler): Response
    {
        return $this->handle($request, new WireOperation('ai.construction_ai.analyze_smeta_421pr', 'POST', self::ANALYZE),
            static fn ($call, SmetaHostGateway $host): array => $handler->execute(
                $call, $host->licensed(...), $host->readAuthorizedSource(...), $host->dispatchMetered(...),
            ));
    }

    public function propose(Request $request, ProposeSmetaRepairWireHandler $handler): Response
    {
        return $this->handle($request, new WireOperation('ai.construction_ai.propose_smeta_repair', 'POST', self::PROPOSE),
            static fn ($call, SmetaHostGateway $host): array => $handler->execute($call, $host->licensed(...), $host->proposeFilesWorktree(...)));
    }

    public function verifyMount(Request $request): Response
    {
        return $this->handle($request, new WireOperation('ai.knowkit.verify_mount', 'POST', self::VERIFY_MOUNT),
            static function ($call, SmetaHostGateway $host): array {
                if (!$host->licensed($call->context, 'vert.construction.enabled')) {
                    throw new WireError('construction_catalogs_unavailable', 403, 'Construction catalogs are unavailable.');
                }
                $pin = (array) $call->payload();
                $code = $pin['catalog_code'] ?? null;
                $digest = $pin['manifest_digest'] ?? null;
                if (!is_string($code) || !preg_match('/\Amnt_rf_[a-z0-9_]{1,40}\z/', $code)
                    || !is_string($digest) || !preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
                    throw new WireError('invalid_catalog_pin', 422, 'A pinned catalog manifest is required.');
                }
                foreach (['remote_catalog_tenant_ulid', 'remote_catalog_kb_ulid', 'pinned_snapshot_ulid'] as $field) {
                    if (!is_string($pin[$field] ?? null) || !preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $pin[$field])) {
                        throw new WireError('invalid_catalog_pin', 422, 'A pinned catalog manifest is required.');
                    }
                }
                return ['verified' => $host->catalogManifestMatches($call, $code, array_intersect_key($pin, array_flip([
                    'remote_catalog_tenant_ulid', 'remote_catalog_kb_ulid', 'pinned_snapshot_ulid', 'manifest_digest',
                ]))), 'catalog_code' => $code, 'manifest_digest' => $digest];
            });
    }

    private function handle(Request $request, WireOperation $operation, \Closure $execute): Response
    {
        try {
            $this->connections->assertIdle();
            if (strlen($request->getContent()) > 1_048_576) {
                throw new WireError('payload_too_large', 413, 'Smeta Wire request exceeds its size limit.');
            }
            $call = $this->wire->verifyRequest(new WireRequest(
                $request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent(),
            ), $operation);
        } catch (Throwable $failure) {
            $error = $failure instanceof WireError ? $failure : new WireError('smeta_unavailable', 503, 'Smeta Wire is unavailable.', true);
            $reply = $this->wire->badRequest($error);
            return new Response($reply->body, $reply->status, $reply->headers);
        }

        try {
            if ($call->context->issuerCell !== 'crm' || $call->context->companyMode->isSystem()
                || $call->context->companyId === null || $call->idempotencyKey === null) {
                throw new WireError('forbidden_issuer', 403, 'An idempotent CRM Wire command is required.');
            }
            if (($call->payload()->operation_id ?? null) !== $call->operationId) {
                throw new WireError('operation_id_mismatch', 422, 'The signed command does not match the operation ID.');
            }
            if (!$this->redis->connection()->set('smeta:wire:nonce:crm:'.$call->context->nonce, '1', 'EX', 65, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            if (!$this->container->bound(SmetaHostGateway::class)) {
                throw new WireError('smeta_unavailable', 503, 'Smeta runtime is unavailable.', true);
            }
            $result = WireResult::applied((object) $execute($call, $this->container->make(SmetaHostGateway::class)),
                $operation->path === self::ANALYZE ? 202 : 200);
        } catch (Throwable $failure) {
            $error = $failure instanceof WireError ? $failure : new WireError('smeta_outcome_unknown', 503, 'Smeta outcome is unconfirmed.', true);
            $result = $this->wire->failure($error, $call->traceparent, $error->status >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
        }
        $reply = $this->wire->response($call, $result);
        return new Response($reply->body, $reply->status, $reply->headers);
    }
}
