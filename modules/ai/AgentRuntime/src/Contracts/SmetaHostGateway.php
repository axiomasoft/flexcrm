<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use Closure;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;

interface SmetaHostGateway
{
    /** Verify the tenant binding, current permission, live slot and feature against the request context. */
    public function licensed(WireContext $context, string $feature): bool;

    /** @return array{name: string, bytes: string, tenant_token: string} */
    public function readAuthorizedSource(WireCall $call, string $sourceRef): array;

    /**
     * Reserve through ControLLM, persist the dispatch intent and acquire the
     * local CAS only for a non-replayed authorization. Recover by operation ID.
     *
     * @param Closure(string): array{agenthub_job_id: string} $submit
     * @return array{agenthub_job_id: string}
     */
    public function dispatchMetered(WireCall $call, string $quotaKey, Closure $submit): array;

    /** Compare the full pin to the manifest on the central read-only catalog connection. */
    public function catalogManifestMatches(WireCall $call, string $catalogCode, array $pin): bool;

    /** Create an isolated Files worktree using the verified parent Wire deadline. */
    public function proposeFilesWorktree(WireCall $call): array;
}
