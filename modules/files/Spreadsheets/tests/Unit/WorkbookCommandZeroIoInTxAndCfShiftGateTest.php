<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Spreadsheets\Application\Command\Actions\CommitSheetCommandAction;
use FlexCrm\Modules\Spreadsheets\Application\Command\Services\CalculateSheetCommandService;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\ConditionalFormattingShift;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculator;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandJournal;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetDocumentMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGenerator;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\GuardedWorkbookRuntime;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\JcsCanonicalJsonAdapter;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\VaulterWorkbookCommandParser;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;
use Vaulter\Sheets\Contracts\WorkbookRuntime;

final class WorkbookCommandZeroIoInTxAndCfShiftGateTest extends TestCase
{
    public function testRuntimeNeverCalledInsideOpenTransaction(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $db = new Connection(new PDO('sqlite::memory:'));
        $database->method('getConnections')->willReturn(['pgsql' => $db]);
        $upstream = $this->createMock(WorkbookRuntime::class);
        $upstream->expects(self::never())->method('exchange');
        $runtime = new GuardedWorkbookRuntime($upstream, new OutsideDatabaseTransaction($database));
        $db->beginTransaction();

        $this->expectException(LogicException::class);
        try {
            $runtime->exchange((object) ['operation' => 'apply', 'workbook' => new stdClass()]);
        } finally {
            $db->rollBack();
        }
    }

    public function testCommitActionFailsImmediatelyInsideOpenTransactionWithZeroIo(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $db = new Connection(new PDO('sqlite::memory:'));
        $database->method('getConnections')->willReturn(['pgsql' => $db]);

        $gate = $this->createMock(TariffGatePort::class);
        $gate->expects(self::never())->method('hasFeature');
        $docs = $this->createMock(SheetDocumentMutation::class);
        $docs->expects(self::never())->method('run');
        $calc = $this->createMock(SheetCommandCalculator::class);
        $calc->expects(self::never())->method('apply');

        $action = $this->buildCommitAction(new OutsideDatabaseTransaction($database), $gate, $this->createStub(SheetPermissionFence::class), $docs, $this->createStub(SheetCommandJournal::class), $calc);
        $input = SheetCommandInput::parse(
            '{"command_id":"cmd-1","expected_generation":1,"policy":"exact_base","commands":[{"kind":"insert_row_before","sheet_id":"s1","row":2,"count":1}],"pv":{"global":1,"drive":1,"node":1,"subject":1}}',
            '"n1.1.0"',
            new JcsCanonicalJsonAdapter(new JcsCanonicalizer()),
            new VaulterWorkbookCommandParser(),
        );

        $db->beginTransaction();
        $this->expectException(LogicException::class);
        try {
            $action->execute($this->scope(), $this->target(), $input);
        } finally {
            $db->rollBack();
        }
    }

    public function testRejectedShiftCanBeConfirmedWithoutChangingTheOriginalWorkbook(): void
    {
        $rule = (object) [
            'cfId' => 'deadline',
            'ranges' => [(object) ['startRow' => 0, 'endRow' => 2, 'startColumn' => 0, 'endColumn' => 0]],
            'rule' => (object) ['type' => 'formula', 'formula' => '=A1>5'],
        ];
        $retained = (object) ['cfId' => 'fill', 'ranges' => $rule->ranges, 'rule' => (object) ['type' => 'number']];
        $resource = (object) [
            'name' => 'SHEET_CONDITIONAL_FORMATTING_PLUGIN',
            'data' => json_encode(['main' => [$rule, $retained]], JSON_THROW_ON_ERROR),
        ];
        $workbook = (object) ['native' => (object) ['resources' => [$resource]]];
        $command = (object) ['kind' => 'insert_row_before', 'sheet_id' => 'main', 'row' => 2, 'count' => 1];
        $gate = new ConditionalFormattingShift();
        try {
            $gate->prepare($workbook, [$command], false);
            self::fail('A shift must prompt for confirmation.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('CF_SHIFT_GATE_CUSTOM_FORMULA', $problem->legacyV1Code());
            self::assertSame('sheets.cf_shift_gate_custom_formula', $problem->errorCode);
            self::assertSame(
                json_encode([['cfId' => 'deadline', 'ranges' => $rule->ranges, 'formula' => '=A1>5']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $problem->context['conflicts_json'],
            );
        }
        $retry = $gate->prepare($workbook, [$command], true);
        self::assertEquals([$retained], json_decode($retry->native->resources[0]->data)->main);
        self::assertEquals([$rule, $retained], json_decode($resource->data)->main);
    }

    public function testCommitActionRejectsWith409CfGateAndCommitsOnConfirmRetry(): void
    {
        $rule = (object) [
            'cfId' => 'deadline',
            'ranges' => [(object) ['startRow' => 0, 'endRow' => 2, 'startColumn' => 0, 'endColumn' => 0]],
            'rule' => (object) ['type' => 'formula', 'formula' => '=A1>5'],
        ];
        $workbook = (object) ['native' => (object) ['resources' => [(object) [
            'name' => 'SHEET_CONDITIONAL_FORMATTING_PLUGIN',
            'data' => json_encode(['main' => [$rule]], JSON_THROW_ON_ERROR),
        ]]]];
        $marker = new SheetMarker(1, 0, str_repeat('a', 64));
        $state = new SheetCommandState('doc-1', 'n1', SheetCommandState::DOCUMENT_TYPE, 'snapshot', null, false, $marker, true, new stdClass());
        $nextMarker = new SheetMarker(1, 1, str_repeat('b', 64));

        $locked = $this->createMock(SheetLockedMutation::class);
        $locked->method('snapshot')->willReturn($state);
        $locked->expects(self::once())->method('replace')->willReturn($nextMarker);

        $docs = $this->createStub(SheetDocumentMutation::class);
        $docs->method('run')->willReturnCallback(static fn (SheetScope $s, SheetTarget $t, \Closure $work) => $work($locked));

        $storedRow = null;
        $journal = $this->createMock(SheetCommandJournal::class);
        $journal->method('find')->willReturnCallback(static function () use (&$storedRow) {
            return $storedRow;
        });
        $journal->method('outcome')->willReturnCallback(static function ($m, stdClass $row, SheetCommandInput $input) {
            self::assertSame('CF_SHIFT_GATE_CUSTOM_FORMULA', $row->error_code);
            self::assertTrue($input->detachFormatting);
            self::assertSame($row->fingerprint, $input->confirmationHash);

            return null;
        });
        $journal->method('claim')->willReturnCallback(static function ($m, $s, $t, $st, SheetCommandInput $input) use (&$storedRow): array {
            $storedRow = (object) ['id' => 'lease-1', 'fingerprint' => $input->inputHash, 'state' => 'running', 'error_code' => null];

            return ['lease-1', 'tok-1'];
        });
        $journal->expects(self::exactly(2))->method('settle')->willReturnCallback(static function ($m, $id, $tok, array $outcome) use (&$storedRow): void {
            if ($outcome['state'] === 'rejected') {
                $storedRow->state = 'rejected';
                $storedRow->error_code = $outcome['error']['code'];
            }
        });

        $calc = $this->createMock(SheetCommandCalculator::class);
        $calc->method('snapshot')->willReturn($workbook);
        $calc->expects(self::once())->method('apply')->willReturnCallback(static function ($t, $b, stdClass $prepared) {
            self::assertSame([], json_decode($prepared->native->resources[0]->data)->main);

            return ['content' => new stdClass(), 'changed_ranges' => [], 'checks' => new stdClass()];
        });

        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('hasFeature')->willReturn(true);

        $action = $this->buildCommitAction(
            new class implements IdleTransaction {
                public function assertIdle(): void {}
            },
            $gate,
            $this->createStub(SheetPermissionFence::class),
            $docs,
            $journal,
            $calc,
        );

        $jcs = new JcsCanonicalJsonAdapter(new JcsCanonicalizer());
        $parser = new VaulterWorkbookCommandParser();
        $firstPayload = '{"command_id":"cmd-cf-1","expected_generation":1,"policy":"exact_base","commands":[{"kind":"insert_row_before","sheet_id":"main","row":1,"count":1}],"pv":{"global":1,"drive":1,"node":1,"subject":1}}';
        $first = $action->execute($this->scope(), $this->target(), SheetCommandInput::parse($firstPayload, '"n1.1.0"', $jcs, $parser));
        self::assertSame('rejected', $first['state']);
        self::assertSame('CF_SHIFT_GATE_CUSTOM_FORMULA', $first['error']['code']);
        self::assertSame(409, $first['error']['status']);

        $confirmPayload = str_replace('exact_base', 'detach_conflicting_cf', $firstPayload);
        $second = $action->execute($this->scope(), $this->target(), SheetCommandInput::parse($confirmPayload, '"n1.1.0"', $jcs, $parser));
        self::assertSame('committed', $second['state']);
        self::assertSame('"n1.1.1"', $second['etag']);
    }

    public function testCanonicalDigestBindsIfMatchPermissionsAndConfirmation(): void
    {
        $rawJcs = new JcsCanonicalizer();
        $jcs = new JcsCanonicalJsonAdapter($rawJcs);
        $parser = new VaulterWorkbookCommandParser();
        $raw = '{"command_id":"a","expected_generation":1,"policy":"exact_base","commands":[{"kind":"insert_row_before","sheet_id":"s","row":2,"count":1}],"pv":{"global":4,"node":3,"drive":2,"subject":1}}';
        $original = SheetCommandInput::parse($raw, '"a.1.1"', $jcs, $parser);
        $ordered = SheetCommandInput::parse($rawJcs->canonicalize($raw), '"a.1.1"', $jcs, $parser);
        $confirmation = SheetCommandInput::parse(str_replace('exact_base', 'detach_conflicting_cf', $raw), '"a.1.1"', $jcs, $parser);
        self::assertSame($original->inputHash, $ordered->inputHash);
        self::assertSame($original->inputHash, $confirmation->confirmationHash);
        self::assertNotSame($original->inputHash, $confirmation->inputHash);
        self::assertNotSame($original->inputHash, SheetCommandInput::parse($raw, '"a.1.2"', $jcs, $parser)->inputHash);
        self::assertNotSame($original->inputHash, SheetCommandInput::parse(str_replace('"subject":1', '"subject":2', $raw), '"a.1.1"', $jcs, $parser)->inputHash);
    }

    public function testDuplicatePermissionCoordinatesAreRejected(): void
    {
        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('invalid_command');
        SheetCommandInput::parse(
            '{"pv":{"subject":1,"subject":2}}',
            null,
            new JcsCanonicalJsonAdapter(new JcsCanonicalizer()),
            new VaulterWorkbookCommandParser(),
        );
    }

    private function buildCommitAction(
        IdleTransaction $idle,
        TariffGatePort $gate,
        SheetPermissionFence $fence,
        SheetDocumentMutation $docs,
        SheetCommandJournal $journal,
        SheetCommandCalculator $calc,
    ): CommitSheetCommandAction {
        return new CommitSheetCommandAction(
            $idle,
            new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
            $fence,
            $docs,
            $journal,
            new CalculateSheetCommandService($idle, $calc, new ConditionalFormattingShift(), new JcsCanonicalJsonAdapter(new JcsCanonicalizer())),
            new class implements UniqueIdGenerator {
                public function uuid7(): string
                {
                    return '018f6543-7b11-7b58-a32e-45c5e1b4f51d';
                }
            },
        );
    }

    private function scope(): SheetScope
    {
        return new class implements SheetScope {
            public function tenantId(): string { return 't1'; }
            public function accountId(): string { return 'a1'; }
            public function actorId(): string { return 'u1'; }
            public function activeRoleId(): ?string { return 'r1'; }
            public function isSystem(): bool { return false; }
        };
    }

    private function target(): SheetTarget
    {
        return new class implements SheetTarget {
            public function driveId(): string { return 'd1'; }
            public function tenantId(): string { return 't1'; }
            public function actorId(): string { return 'u1'; }
            public function actorType(): string { return 'org_user'; }
            public function nodeId(): string { return 'n1'; }
        };
    }
}
