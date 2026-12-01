<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;
use FlexCrm\Modules\AgentRuntime\Domain\{ApprovalProof, ConfirmationDispatch, Integrity, ToolPreview};

interface ConfirmationStore
{
    public function prepare(RuntimePrincipal $scope, ToolPreview $preview): ToolPreview;

    public function find(RuntimePrincipal $scope, string $id): ToolPreview;

    public function claim(ToolPreview $preview, ApprovalProof $proof, Integrity $observed): ConfirmationDispatch;

    /** @param array<string, mixed> $response */
    public function finish(ToolPreview $preview, ApprovalProof $proof, int $status, array $response): void;
}
