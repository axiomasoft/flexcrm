<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use stdClass;

interface ToolHandler
{
    public function definition(): ToolDefinition;

    /** Validate the closed input schema and derive the complete ACL target, without I/O. */
    public function target(#[\SensitiveParameter] stdClass $arguments): ToolTarget;

    /** Read the current version under the initiator's effective access, without side effects. */
    public function version(ToolCommand $command): int;

    /**
     * The owning cell must enforce the expected version in the same transaction as its write,
     * recheck the exact active-role intersection, and record operationId and ai_agent provenance.
     *
     * @return array<string, mixed>
     */
    public function execute(ToolCommand $command): array;

    /** Resolve an uncertain execution by durable operation ID. Null means its outcome is still unresolved.
     * @return array<string, mixed>|null
     */
    public function reconcile(ToolCommand $command): ?array;
}
