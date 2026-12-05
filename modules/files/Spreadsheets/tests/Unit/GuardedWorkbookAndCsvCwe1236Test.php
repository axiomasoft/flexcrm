<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Spreadsheets\Application\Actions\ApplySheetProposalAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\ApplySheetProposalInput;
use FlexCrm\Modules\Spreadsheets\Application\Actions\CreateUniverSheetAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\CreateUniverSheetInput;
use FlexCrm\Modules\Spreadsheets\Application\Actions\ExportRangeCsvAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\ExportRangeCsvInput;
use FlexCrm\Modules\Spreadsheets\Application\Queries\DescribeWorkbookInput;
use FlexCrm\Modules\Spreadsheets\Application\Queries\DescribeWorkbookQuery;
use FlexCrm\Modules\Spreadsheets\Application\Queries\ReadSheetRangeInput;
use FlexCrm\Modules\Spreadsheets\Application\Queries\ReadSheetRangeQuery;
use FlexCrm\Modules\Spreadsheets\Application\Services\GuardedWorkbookRuntime;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsScopeServiceProvider;
use FlexCrm\Modules\Spreadsheets\Presentation\Console\SyncSpreadsheetsTariffCommand;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class GuardedWorkbookAndCsvCwe1236Test extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000010';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000011';

    public function testCsvExportNeutralizesCwe1236FormulasAndEnforcesRowCap(): void
    {
        $idle = new class implements IdleTransaction {
            public function assertIdle(): void {}
        };

        $export = new ExportRangeCsvAction(
            rowsProvider: static fn (): array => [
                ['=CMD("calc")', '+1+1', '-1', '@SUM(A1:A2)', "\t=1", "\r+2", 'plain'],
            ],
            idle: $idle,
        );

        $ctx = $this->makeContext('mcp', null);
        $result = $export->execute(new ExportRangeCsvInput(self::NODE_ID, 'sheet-1', 'A1:G1'), $ctx);

        self::assertSame(1, $result->rowCount);
        self::assertSame('sheets.export.completed.v1', $result->outboxEvent);
        self::assertStringContainsString("'=CMD(\"\"calc\"\")", $result->csvContent);
        self::assertStringContainsString("'+1+1", $result->csvContent);
        self::assertStringContainsString("'-1", $result->csvContent);
        self::assertStringContainsString("'@SUM(A1:A2)", $result->csvContent);
        self::assertStringContainsString("'\t=1", $result->csvContent);
        self::assertStringContainsString("'\r+2", $result->csvContent);
        self::assertStringContainsString(',plain', $result->csvContent);

        $tooMany = new ExportRangeCsvAction(
            rowsProvider: static fn (): array => array_fill(0, 2001, ['x']),
            idle: $idle,
        );
        try {
            $_ = $tooMany->execute(new ExportRangeCsvInput(self::NODE_ID, 'sheet-1', 'A1:A2001'), $ctx);
            self::fail('Expected 422 when CSV rows exceed 2000.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.row_limit_exceeded', $problem->errorCode);
        }
    }

    public function testCreateUniverSheetDescribeAndReadRangeWith900sToken(): void
    {
        $idle = new class implements IdleTransaction {
            public function assertIdle(): void {}
        };
        $ctx = $this->makeContext('mcp', null);

        $create = new CreateUniverSheetAction(
            workbookCreator: static fn (array $data): array => [
                'node_id' => self::NODE_ID,
                'unit_id' => $data['unit_id'],
            ],
        );
        $created = $create->execute(new CreateUniverSheetInput(self::DRIVE_ID, 'Budget 2026'), $ctx);
        self::assertSame('univerAPI.getCollaboration().loadSheetAsync(unitId)', $created->loadMethod);
        self::assertSame(['files.node.created.v1', 'files.sheets.projection_ready.v1'], $created->outboxEvents);

        $describe = new DescribeWorkbookQuery(
            workbookLoader: static fn (): array => [
                'unit_id' => $created->unitId,
                'workbook_rev' => 5,
                'sheets' => [['sheet_id' => 's1', 'name' => 'Sheet1', 'row_count' => 100, 'col_count' => 26]],
                'protected_ranges' => [['sheet_id' => 's1', 'range' => 'A1:B2', 'read_only' => true]],
            ],
        );
        $described = $describe->execute(new DescribeWorkbookInput(self::NODE_ID), $ctx);
        self::assertSame(5, $described->workbookRev);
        self::assertCount(1, $described->protectedRanges);

        $now = 1_700_000_000;
        $read = new ReadSheetRangeQuery(
            rangeReader: static fn (): array => [
                'workbook_rev' => 5,
                'cells' => [['r' => 0, 'c' => 0, 'v' => 'Total']],
            ],
            idle: $idle,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now,
        );
        $range = $read->execute(new ReadSheetRangeInput(self::NODE_ID, 's1', 'A1:A1'), $ctx);
        self::assertSame(5, $range->workbookRev);
        self::assertNotSame('', $range->readToken);
    }

    public function testGuardedWorkbookForcesTextType4OrRejects403WhenFormulaPermissionDisabled(): void
    {
        $idle = new class implements IdleTransaction {
            public function assertIdle(): void {}
        };
        $runtime = new GuardedWorkbookRuntime($idle);
        $now = 1_700_000_000;
        $ctx = $this->makeContext('mcp', null);

        $read = new ReadSheetRangeQuery(
            rangeReader: static fn (): array => ['workbook_rev' => 5, 'cells' => []],
            idle: $idle,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now,
        );
        $token = $read->execute(new ReadSheetRangeInput(self::NODE_ID, 's1', 'A1:B2'), $ctx)->readToken;

        // 0. Missing AEAD key fails closed with 503
        $missingKeyRead = new ReadSheetRangeQuery(
            rangeReader: static fn (): array => ['workbook_rev' => 5, 'cells' => []],
            idle: $idle,
            clockSeconds: static fn (): int => $now,
        );
        try {
            $_ = $missingKeyRead->execute(new ReadSheetRangeInput(self::NODE_ID, 's1', 'A1:B2'), $ctx);
            self::fail('Expected 503 when AEAD key is missing.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.aead_key_missing', $problem->errorCode);
            self::assertSame(503, $problem->httpStatus());
        }

        $verifier = static fn (array $approval): bool => $approval['account_id'] === self::ACCOUNT_ID
            && $approval['actor_user_id'] === self::USER_ID
            && $approval['node_id'] === self::NODE_ID
            && $approval['confirmation_token'] === 'at1:human-approved-1';

        $apply = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): array => [
                'workbook_rev' => 5,
                'legal_hold_active' => false,
                'can_write_formulas' => false,
                'strict_reject_formulas' => false,
            ],
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 300,
            approvalVerifier: $verifier,
        );

        // 1. Force text (t = 4) when server-side formula permission is disabled
        $forced = $apply->execute(new ApplySheetProposalInput(
            nodeId: self::NODE_ID,
            sheetId: 's1',
            readToken: $token,
            cells: [['r' => 0, 'c' => 0, 'f' => '=SUM(B1:B10)', 't' => 2]],
            confirmationToken: 'at1:human-approved-1',
        ), $ctx);
        self::assertSame(4, $forced->appliedCells[0]['t']);
        self::assertSame('=SUM(B1:B10)', $forced->appliedCells[0]['v']);
        self::assertArrayNotHasKey('f', $forced->appliedCells[0]);
        self::assertFalse(property_exists(ApplySheetProposalInput::class, 'canWriteFormulas'));

        // 1b. Preserves formula only when server-side permission grants can_write_formulas=true
        $formulaAllowedApply = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): array => [
                'workbook_rev' => 5,
                'legal_hold_active' => false,
                'can_write_formulas' => true,
            ],
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 300,
            approvalVerifier: $verifier,
        );
        $allowed = $formulaAllowedApply->execute(new ApplySheetProposalInput(
            nodeId: self::NODE_ID,
            sheetId: 's1',
            readToken: $token,
            cells: [['r' => 0, 'c' => 0, 'f' => '=SUM(B1:B10)', 't' => 2]],
            confirmationToken: 'at1:human-approved-1',
        ), $ctx);
        self::assertSame('=SUM(B1:B10)', $allowed->appliedCells[0]['f']);
        self::assertSame(2, $allowed->appliedCells[0]['t']);

        // 2. Strict 403 rejection when server-side state enforces strict_reject_formulas=true
        $strictApply = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): array => [
                'workbook_rev' => 5,
                'legal_hold_active' => false,
                'can_write_formulas' => false,
                'strict_reject_formulas' => true,
            ],
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 300,
            approvalVerifier: $verifier,
        );
        try {
            $_ = $strictApply->execute(new ApplySheetProposalInput(
                nodeId: self::NODE_ID,
                sheetId: 's1',
                readToken: $token,
                cells: [['r' => 0, 'c' => 0, 'v' => '=CMD("calc")']],
                confirmationToken: 'at1:human-approved-1',
            ), $ctx);
            self::fail('Expected 403 when strict_reject_formulas=true.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.formula_write_forbidden', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // 3. Missing HITL gate or forged at1: token -> 428
        try {
            $_ = $apply->execute(new ApplySheetProposalInput(
                nodeId: self::NODE_ID,
                sheetId: 's1',
                readToken: $token,
                cells: [['r' => 0, 'c' => 0, 'v' => 'ok']],
            ), $ctx);
            self::fail('Expected 428 without HITL confirmation.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        try {
            $_ = $apply->execute(new ApplySheetProposalInput(
                nodeId: self::NODE_ID,
                sheetId: 's1',
                readToken: $token,
                cells: [['r' => 0, 'c' => 0, 'v' => 'ok']],
                confirmationToken: 'at1:forged-unverified',
            ), $ctx);
            self::fail('Expected 428 for unverified at1: confirmation token.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        // 4. Expired read_token (> 900s) -> 401
        $expiredApply = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): array => ['workbook_rev' => 5],
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 901,
            approvalVerifier: $verifier,
        );
        try {
            $_ = $expiredApply->execute(new ApplySheetProposalInput(
                nodeId: self::NODE_ID,
                sheetId: 's1',
                readToken: $token,
                cells: [['r' => 0, 'c' => 0, 'v' => 'ok']],
                confirmationToken: 'at1:human-approved-1',
            ), $ctx);
            self::fail('Expected 401 for expired read_token.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.read_token_expired', $problem->errorCode);
            self::assertSame(401, $problem->httpStatus());
        }
    }

    public function testMissingWorkbookRevisionProofFailsClosedOnReadDescribeAndApply(): void
    {
        $idle = new class implements IdleTransaction {
            public function assertIdle(): void {}
        };
        $ctx = $this->makeContext('mcp', null);
        $now = 1_700_000_000;

        $read = new ReadSheetRangeQuery(
            rangeReader: static fn (): array => ['cells' => [['r' => 0, 'c' => 0, 'v' => 'Total']]],
            idle: $idle,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now,
        );
        foreach ([null, 0, -1, '5'] as $revision) {
            $missing = new ReadSheetRangeQuery(
                rangeReader: static fn () => ['workbook_rev' => $revision, 'cells' => []],
                idle: $idle,
                aeadKey: 'test-sheets-aead-key',
                clockSeconds: static fn (): int => $now,
            );
            $reader = $revision === null ? $read : $missing;
            try {
                $_ = $reader->execute(new ReadSheetRangeInput(self::NODE_ID, 's1', 'A1:A1'), $ctx);
                self::fail('Expected 409 when the range payload has no workbook revision proof.');
            } catch (DomainProblem $problem) {
                self::assertSame('sheets.workbook_proof_required', $problem->errorCode);
                self::assertSame(409, $problem->httpStatus());
            }
        }

        $describe = new DescribeWorkbookQuery(workbookLoader: static fn (): array => [
            'unit_id' => 'unit',
            'sheets' => [],
        ]);
        try {
            $_ = $describe->execute(new DescribeWorkbookInput(self::NODE_ID), $ctx);
            self::fail('Expected 409 when the workbook payload has no revision proof.');
        } catch (DomainProblem $problem) {
            self::assertSame('sheets.workbook_proof_required', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        $proven = new ReadSheetRangeQuery(
            rangeReader: static fn (): array => ['workbook_rev' => 5, 'cells' => []],
            idle: $idle,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now,
        );
        $token = $proven->execute(new ReadSheetRangeInput(self::NODE_ID, 's1', 'A1:A1'), $ctx)->readToken;
        $verifier = static fn (): bool => true;
        $runtime = new GuardedWorkbookRuntime($idle, static function (): never {
            self::fail('A proposal must not reach the runtime without a workbook revision proof.');
        });
        $input = new ApplySheetProposalInput(
            nodeId: self::NODE_ID,
            sheetId: 's1',
            readToken: $token,
            cells: [['r' => 0, 'c' => 0, 'v' => 'ok']],
            confirmationToken: 'at1:human-approved-1',
        );

        $unwired = new ApplySheetProposalAction(
            runtime: $runtime,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 1,
            approvalVerifier: $verifier,
        );
        $withoutRevision = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): array => ['legal_hold_active' => false],
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 1,
            approvalVerifier: $verifier,
        );
        $missingWorkbook = new ApplySheetProposalAction(
            runtime: $runtime,
            stateReader: static fn (): ?array => null,
            aeadKey: 'test-sheets-aead-key',
            clockSeconds: static fn (): int => $now + 1,
            approvalVerifier: $verifier,
        );
        foreach ([$unwired, $withoutRevision, $missingWorkbook] as $apply) {
            try {
                $_ = $apply->execute($input, $ctx);
                self::fail('Expected 409 when the live workbook revision proof is missing.');
            } catch (DomainProblem $problem) {
                self::assertSame('sheets.workbook_proof_required', $problem->errorCode);
                self::assertSame(409, $problem->httpStatus());
            }
        }
    }

    public function testScopeProviderAndCommandMovedOutOfBootstrapProviders(): void
    {
        self::assertTrue(class_exists(SpreadsheetsScopeServiceProvider::class));
        self::assertTrue(class_exists(SyncSpreadsheetsTariffCommand::class));

        $providersFile = (string) file_get_contents(dirname(__DIR__, 5).'/apps/files/bootstrap/providers.php');
        self::assertStringNotContainsString('class FilesSheetsScopeServiceProvider', $providersFile);
        self::assertStringNotContainsString('class FilesSheetsTariffCommand', $providersFile);
        self::assertStringContainsString('SpreadsheetsScopeServiceProvider::class', $providersFile);
    }

    private function makeContext(string $channel, ?string $callerCell): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'addon:sheets'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-0000000000ee'),
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }
}
