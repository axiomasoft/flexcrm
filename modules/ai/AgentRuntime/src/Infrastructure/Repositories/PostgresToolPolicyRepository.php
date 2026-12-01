<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories;

use FlexCrm\Modules\AgentRuntime\Application\Ports\ToolPolicyStore;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;
use Illuminate\Database\PostgresConnection;

final readonly class PostgresToolPolicyRepository implements ToolPolicyStore
{
    public function __construct(private TenantAgentDatabase $db) {}

    public function matchesExternalPin(RuntimePrincipal $scope, string $tool, string $hash): bool
    {
        return $this->db->run($scope, static function (PostgresConnection $db) use ($scope, $tool, $hash): bool {
            $db->update(<<<'SQL'
                UPDATE ai.ai_tool_policies SET is_quarantined = true, updated_at = now()
                WHERE company_id = ? AND tool_canonical_name = ? AND NOT is_quarantined
                    AND pinned_schema_sha256 IS DISTINCT FROM ?
                SQL, [$scope->company(), $tool, $hash]);

            return $db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT 1 FROM ai.ai_tool_policies WHERE company_id = ? AND tool_canonical_name = ?
                    AND pinned_schema_sha256 = ? AND NOT is_quarantined)
                SQL, [$scope->company(), $tool, $hash], false) === true;
        });
    }
}
