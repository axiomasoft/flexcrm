<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use FlexCrm\Modules\Spreadsheets\Application\Command\Actions\CommitSheetCommandAction;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\CommitSheetCommandsInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetPayloadOutput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParser;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SheetExecutionGateway;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.sheets.commands', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Commit deterministic spreadsheet commands')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/{node}/commands')]
#[RequiresPermission('files.sheet.edit')]
#[RequiresEntitlement(featureKey: 'files.sheets.enabled')]
final readonly class CommitSheetCommandsAction
{
    private const array ALLOWED_FIELDS = ['command_id', 'policy', 'expected_generation', 'commands', 'pv'];

    public function __construct(
        private CommitSheetCommandAction $commands,
        private CanonicalJson $jcs,
        private SheetCommandParser $parser,
        private IdleTransaction $idle,
        private SheetExecutionGateway $gateway,
        private ?SheetExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] CommitSheetCommandsInput $in, OperationContext $ctx): SheetPayloadOutput
    {
        $this->idle->assertIdle();
        $exec = $this->executionScope ?? throw SpreadsheetsProblems::fromCode('forbidden', 403);

        if (array_diff($in->providedFields, self::ALLOWED_FIELDS) !== []) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }

        $raw = json_encode(array_filter([
            'command_id' => $in->commandId,
            'policy' => $in->policy,
            'expected_generation' => $in->expectedGeneration,
            'commands' => $in->commands,
            'pv' => $in->pv,
        ], static fn (mixed $v): bool => $v !== null), JSON_THROW_ON_ERROR);

        $input = SheetCommandInput::parse($raw, $in->ifMatch ?? $exec->ifMatch, $this->jcs, $this->parser);
        [$scope, $target] = $this->gateway->resolveTarget($exec->scope, $exec->driveContext, $in->node);
        $result = $this->commands->execute($scope, $target, $input);

        return new SheetPayloadOutput($result);
    }
}
