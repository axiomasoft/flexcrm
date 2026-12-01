<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application;

use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficePrincipal;

interface OfficeRunAuthority
{
    /** Resolve the original actor against live identity, role, tariff and policy state. */
    public function forWorker(string $accountId, string $companyId, string $runId): ?OfficePrincipal;

    /** Authorize session delivery against the live role, session ownership and resource ACL. */
    public function mayReadSession(OfficePrincipal $principal, string $sessionId): bool;

    public function runtime(OfficePrincipal $principal, string $runId): RunContext;
}
