<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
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
 * Wire #15* (`files.nodes.create_univer_sheet`) — creates a Univer workbook node with deterministic `unitId`
 * loaded via `univerAPI.getCollaboration().loadSheetAsync(unitId)`.
 */
#[Operation(
    id: 'files.nodes.create_univer_sheet',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Create a Univer spreadsheet workbook node with unitId.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/workbooks', successStatus: 201)]
#[ExposeWire(
    path: '/internal/v1/files/nodes/create-univer-sheet',
    allowedCallers: ['crm', 'files', 'ai'],
    mutation: true,
)]
#[RequiresPermission('sheets.workbook.create')]
#[RequiresEntitlement(featureKey: 'sheets.core.enabled', appSlot: 'addon:sheets')]
final readonly class CreateUniverSheetAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string UNIT_NS = '01950000-0000-7000-8000-000000054ee7';

    /**
     * @param Closure(array<string, mixed>): array{node_id: string, unit_id: string} $workbookCreator
     */
    public function __construct(
        private Closure $workbookCreator,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(CreateUniverSheetInput $input, OperationContext $ctx): CreateUniverSheetOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        if (preg_match(self::UUID_PATTERN, $input->driveId) !== 1
            || ($input->parentId !== null && preg_match(self::UUID_PATTERN, $input->parentId) !== 1)) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Valid drive_id and optional parent_id UUIDs are required.');
        }

        $name = trim($input->name);
        if ($name === '' || mb_strlen($name) > 255 || str_contains($name, '/') || str_contains($name, '\\')) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Workbook name must be 1..255 characters.');
        }

        $jcsDigest = hash('sha256', $this->jcs->canonicalizeValue([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'drive_id' => strtolower($input->driveId),
            'parent_id' => $input->parentId !== null ? strtolower($input->parentId) : null,
            'name' => $name,
            'idempotency_key' => $ctx->idempotencyKey,
        ]));

        if ($input->unitId !== null && preg_match(self::UUID_PATTERN, $input->unitId) !== 1) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'unit_id must be a valid UUID.');
        }

        $unitId = $input->unitId !== null ? strtolower($input->unitId) : self::uuidV5(self::UNIT_NS, $jcsDigest);
        $created = ($this->workbookCreator)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'drive_id' => strtolower($input->driveId),
            'parent_id' => $input->parentId !== null ? strtolower($input->parentId) : null,
            'name' => $name,
            'unit_id' => $unitId,
            'created_by_user_id' => $ctx->actorUserId->value,
            'jcs_digest' => $jcsDigest,
        ]);

        return new CreateUniverSheetOutput(
            nodeId: $created['node_id'],
            unitId: $created['unit_id'],
            loadMethod: 'univerAPI.getCollaboration().loadSheetAsync(unitId)',
            jcsDigest: $jcsDigest,
            outboxEvents: ['files.node.created.v1', 'files.sheets.projection_ready.v1'],
        );
    }

    private static function uuidV5(string $ns, string $name): string
    {
        $hash = sha1(str_replace('-', '', $ns).$name);

        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            (hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80,
            substr($hash, 18, 2),
            substr($hash, 20, 12),
        );
    }
}

final readonly class CreateUniverSheetInput
{
    public function __construct(
        public string $driveId,
        public string $name,
        public ?string $parentId = null,
        public ?string $unitId = null,
    ) {}
}

final readonly class CreateUniverSheetOutput
{
    /** @param list<string> $outboxEvents */
    public function __construct(
        public string $nodeId,
        public string $unitId,
        public string $loadMethod,
        public string $jcsDigest,
        public array $outboxEvents,
    ) {}
}
