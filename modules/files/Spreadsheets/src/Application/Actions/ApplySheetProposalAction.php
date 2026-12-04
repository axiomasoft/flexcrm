<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Spreadsheets\Application\Queries\ReadSheetRangeQuery;
use FlexCrm\Modules\Spreadsheets\Application\Services\GuardedWorkbookRuntime;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `sheets_propose_formula_or_values` (`[HITL]`) — verifies AEAD `read_token` and routes
 * cell writes through `GuardedWorkbookRuntime` (`t = 4` Force text or `403` when formula permission is off).
 */
#[Operation(
    id: 'sheets.workbooks.apply_proposal',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Apply proposed formulas or cell values via GuardedWorkbookRuntime after human confirmation.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/workbooks/{nodeId}/proposals')]
#[ExposeWire(
    path: '/internal/v1/sheets/workbooks/apply-proposal',
    allowedCallers: ['files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'sheets_propose_formula_or_values',
    description: 'Apply proposed formulas or values through GuardedWorkbookRuntime after human confirmation.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('sheets.workbook.edit')]
#[RequiresEntitlement(featureKey: 'sheets.core.enabled', appSlot: 'addon:sheets')]
final readonly class ApplySheetProposalAction
{
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{4,124}\z/';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param ?Closure(string, string, string): ?array<string, mixed> $stateReader
     * @param ?Closure(): int $clockSeconds
     * @param ?Closure(array{account_id: string, company_id: string, actor_user_id: string, node_id: string, sheet_id: string, proposal_digest: string, confirmation_token: string}, OperationContext): bool $approvalVerifier
     * @param ?Closure(OperationContext, string): array{can_write_formulas?: bool, strict_reject_formulas?: bool} $formulaPermissionResolver
     */
    public function __construct(
        private GuardedWorkbookRuntime $runtime,
        private ?Closure $stateReader = null,
        private string $aeadKey = '',
        private ?Closure $clockSeconds = null,
        private ?Closure $approvalVerifier = null,
        private ?Closure $formulaPermissionResolver = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(ApplySheetProposalInput $input, OperationContext $ctx): ApplySheetProposalOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1 || trim($input->sheetId) === '' || $input->cells === []) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId, sheetId, and non-empty cells are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        $proposalDigest = hash('sha256', $this->jcs->canonicalizeValue([
            'node_id' => strtolower($input->nodeId),
            'sheet_id' => $input->sheetId,
            'cells' => $input->cells,
        ]));
        $this->assertHitlApproved($input, $ctx, $companyId, $proposalDigest);

        if (trim($input->readToken) === '') {
            throw SpreadsheetsProblems::fromCode('invalid_read_token', 401, detail: 'AEAD read_token is required.');
        }

        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();
        $claims = ReadSheetRangeQuery::verifyReadToken($input->readToken, $this->aeadKey, $ctx, strtolower($input->nodeId), $now);

        $state = $this->stateReader !== null ? ($this->stateReader)($ctx->accountId->value, $companyId, strtolower($input->nodeId)) : null;
        if (($state['legal_hold_active'] ?? false) === true) {
            throw SpreadsheetsProblems::fromCode('blocked_by_legal_hold', 423, detail: 'Active LegalHold blocks workbook edits.');
        }

        $currentRev = (int) ($state['workbook_rev'] ?? $claims['rev']);
        if ($currentRev !== $claims['rev']) {
            throw SpreadsheetsProblems::fromCode('version_conflict', 409, detail: 'Workbook revision changed since read_token was issued.');
        }

        $resolverPerms = $this->formulaPermissionResolver !== null
            ? ($this->formulaPermissionResolver)($ctx, strtolower($input->nodeId))
            : null;
        $canWriteFormulas = ($resolverPerms === null || ($resolverPerms['can_write_formulas'] ?? false) === true)
            && (! isset($state['can_write_formulas']) || $state['can_write_formulas'] === true)
            && ($resolverPerms !== null || isset($state['can_write_formulas']));
        $strictReject = (($resolverPerms['strict_reject_formulas'] ?? false) === true)
            || (($state['strict_reject_formulas'] ?? false) === true);

        $reply = $this->runtime->exchange(
            (object) [
                'node_id' => strtolower($input->nodeId),
                'sheet_id' => $input->sheetId,
                'workbook_rev' => $currentRev,
                'cells' => $input->cells,
            ],
            canWriteFormulas: $canWriteFormulas,
            strictReject: $strictReject,
        );

        /** @var list<array<string, mixed>> $appliedCells */
        $appliedCells = array_values((array) ($reply->cells ?? []));

        return new ApplySheetProposalOutput(
            nodeId: strtolower($input->nodeId),
            sheetId: $input->sheetId,
            workbookRev: $currentRev + 1,
            appliedCells: $appliedCells,
            outboxEvents: ['files.sheets.projection_ready.v1', 'files.revision.committed.v1'],
        );
    }

    private function assertHitlApproved(
        ApplySheetProposalInput $input,
        OperationContext $ctx,
        string $companyId,
        string $proposalDigest,
    ): void {
        $token = $input->confirmationToken ?? $ctx->idempotencyKey;
        if ($token === null || preg_match(self::AT1_PATTERN, $token) !== 1) {
            throw SpreadsheetsProblems::fromCode('confirmation_required', 428, detail: 'HITL confirmation gate (at1:) is required.');
        }

        if ($this->approvalVerifier === null) {
            throw SpreadsheetsProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'ApprovedCommandContextResolver approval verifier is required to apply workbook proposals.',
            );
        }

        $verified = ($this->approvalVerifier)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'actor_user_id' => $ctx->actorUserId->value,
            'node_id' => strtolower($input->nodeId),
            'sheet_id' => $input->sheetId,
            'proposal_digest' => $proposalDigest,
            'confirmation_token' => $token,
        ], $ctx);

        if (! $verified) {
            throw SpreadsheetsProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'HITL confirmation token failed ApprovedCommandContextResolver verification.',
            );
        }
    }
}

final readonly class ApplySheetProposalInput
{
    /** @param list<array{r: int, c: int, v?: string|int|bool|null, f?: ?string, t?: ?int}> $cells */
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public string $readToken,
        public array $cells,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class ApplySheetProposalOutput
{
    /**
     * @param list<array<string, mixed>> $appliedCells
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public int $workbookRev,
        public array $appliedCells,
        public array $outboxEvents,
    ) {}
}
