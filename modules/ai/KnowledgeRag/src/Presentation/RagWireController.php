<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Presentation;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\{WireError, WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\KnowledgeRag\Application\{RequestSubjectErasure, SearchCatalogs, SearchChunks};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\WireEntitlements;
use FlexCrm\Modules\McpHub\Contracts\{McpCallContext, McpDeadline, McpIdentity, McpPrincipal, PrincipalAuthority};
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class RagWireController
{
    public const array ROUTES = [
        '/internal/v1/knowkit/rag/search-federated' => 'ai.knowkit.search_federated',
        '/internal/v1/knowkit/erasure/purge-subject' => 'ai.knowkit.purge_subject',
        '/internal/v1/knowkit/catalogs/verify-mount' => 'ai.knowkit.verify_mount',
    ];

    public function __construct(private WireProtocol $wire, private Factory $redis, private ConnectionHygiene $hygiene,
        private PrincipalAuthority $authority, private WireEntitlements $entitlements, private SearchChunks $chunks,
        private SearchCatalogs $catalogs, private RequestSubjectErasure $erasure) {}

    public function __invoke(Request $request): Response
    {
        $start = hrtime(true);
        $path = $request->getPathInfo();
        $name = self::ROUTES[$path] ?? throw new InvalidArgumentException('Unknown RAG route.');
        try {
            if (strlen($request->getContent()) > 49_152) {
                throw new WireError('payload_too_large', 413, 'RAG payload exceeds its size limit.');
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent()),
                new WireOperation($name, 'POST', $path, mutation: $name === 'ai.knowkit.purge_subject'),
            );
        } catch (WireError $error) {
            return self::http($this->wire->badRequest($error));
        }

        try {
            $this->hygiene->assertIdle();
            $result = $this->dispatch($call, new McpDeadline($call->admittedBudgetMs, $start));
        } catch (Throwable $failure) {
            $error = match (true) {
                $failure instanceof WireError => $failure,
                $failure instanceof InvalidArgumentException => new WireError('invalid_rag_payload', 422, 'Invalid knowledge request.'),
                default => new WireError('rag_unavailable', 503, 'Knowledge retrieval is unavailable.', true),
            };
            $result = $this->wire->failure($error, $call->traceparent,
                $error->status >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
        }

        return self::http($this->wire->response($call, $result));
    }

    private function dispatch(WireCall $call, McpDeadline $deadline): WireResult
    {
        $signed = $call->context;
        $mutation = $call->operation->mutation;
        $issuers = $mutation ? ['central', 'crm', 'comms', 'files'] : ['crm', 'files', 'comms'];
        if (!in_array($signed->issuerCell, $issuers, true) || $signed->companyId === null
            || $signed->companyMode->isSystem() || $signed->activeRoleId === null || $signed->activeRoleSlug === null
            || $signed->accountId !== config('proxyma.policy.project_defaults.tenant_account_id')
            || $signed->incarnation !== config('proxyma.policy.project_defaults.tenant_incarnation')) {
            throw new WireError('forbidden_issuer', 403, 'A bound company caller is required.');
        }
        $nonce = 'ai:rag:wire:'.hash('sha256', $signed->issuerCell.':'.$signed->accountId.':'.$signed->nonce);
        if (!$this->redis->connection()->set($nonce, '1', 'EX', 65, 'NX')) {
            throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
        }
        $identity = new McpIdentity($signed->accountId, $signed->incarnation, $signed->companyId, $signed->companyMode->value,
            $signed->actorId, $signed->activeRoleId, $signed->activeRoleSlug, $signed->roleRevision, $signed->policyEpoch,
            $signed->accessEpoch, $signed->orgEpoch);
        $context = new McpCallContext(new McpPrincipal($identity, 'user', null, [], [], [], []), $deadline, $call->traceparent);
        $payload = $call->payload();
        if ($mutation) {
            RagInput::erasure($payload);

            return WireResult::applied((object) $this->erasure->execute($context, $call, $payload), status: 202);
        }

        if (!$this->authority->permits($context)) {
            throw new WireError('role_forbidden', 403, 'A current active role is required.');
        }
        if ($call->operation->name === 'ai.knowkit.verify_mount') {
            RagInput::mount($payload);

            return WireResult::applied((object) ['verified' => $this->catalogs->verify($this->withFeatures($context), $payload->catalog_code)]);
        }
        RagInput::search($payload);
        $top = $payload->top_k ?? 10;
        $hits = $this->chunks->execute($context, $payload->query_text, $top, $payload->source_filters->folder ?? null);
        $catalogs = ($payload->include_catalogs ?? false)
            ? $this->catalogs->execute($this->withFeatures($context), $payload->query_text, $top) : [];

        return WireResult::applied((object) ['chunks' => $hits, 'catalogs' => $catalogs]);
    }

    private function withFeatures(McpCallContext $context): McpCallContext
    {
        $principal = new McpPrincipal($context->principal->identity, 'user', null, $this->entitlements->features($context), [], [], []);

        return new McpCallContext($principal, $context->deadline, $context->traceparent);
    }

    private static function http(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }
}
