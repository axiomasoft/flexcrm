<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use Closure;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ListDocumentCommentsInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * `collab.comments.list` / MCP `office_list_comments` — lists up to 50 comment threads
 * with anchor status (`active` or `orphaned`).
 */
#[Operation(id: 'collab.comments.index', mutation: false, summary: 'List up to 50 anchored review comment threads with active/orphaned status')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/comments')]
#[ExposeWire(
    path: '/internal/v1/collab/comments/list',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'office_list_comments',
    description: 'List up to 50 comment threads on a collaborative document with active or orphaned anchor status.',
    readOnlyHint: true,
)]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled', appSlot: 'addon:collab')]
final readonly class ListDocumentCommentsQuery
{
    public const int MAX_MCP_THREADS = 50;

    /**
     * @param ?Closure(string, string, string, int, ?string): array{data: list<array<string, mixed>>, next_cursor: ?string} $commentsProvider
     */
    public function __construct(
        private ?ReviewGateway $review = null,
        private ?CollabExecutionScope $executionScope = null,
        private ?Closure $commentsProvider = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ListDocumentCommentsInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $maxLimit = $ctx->channel === 'mcp' ? self::MAX_MCP_THREADS : 100;
        if ($in->limit < 1 || $in->limit > $maxLimit || ($in->cursor !== null && strlen($in->cursor) > 2048)) {
            throw CollabProblems::validation('Invalid pagination parameters.');
        }

        if ($this->commentsProvider !== null) {
            if (! PermissionScope::isUuid($in->id)) {
                throw CollabProblems::validation('Valid document node UUID is required.');
            }
            $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
            $result = ($this->commentsProvider)($ctx->accountId->value, $companyId, strtolower($in->id), min(self::MAX_MCP_THREADS, $in->limit), $in->cursor);
            $threads = [];
            foreach (array_slice($result['data'], 0, self::MAX_MCP_THREADS) as $thread) {
                $status = (string) ($thread['anchor_status'] ?? 'active');
                if (! in_array($status, ['active', 'orphaned'], true)) {
                    $status = 'orphaned';
                }
                $thread['anchor_status'] = $status;
                $threads[] = $thread;
            }

            return new CollabPayloadOutput(['data' => $threads, 'next_cursor' => $result['next_cursor'] ?? null]);
        }

        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $review = $this->review ?? throw CollabProblems::fromCode('review_gateway_unavailable', 503, retryable: true);

        return new CollabPayloadOutput($review->pageComments($exec->scope, $exec->actor, $in->id, $in->limit, $in->cursor));
    }
}
