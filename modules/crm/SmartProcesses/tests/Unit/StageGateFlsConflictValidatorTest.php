<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Services\StageGateFlsConflictValidator;
use PHPUnit\Framework\TestCase;

final class StageGateFlsConflictValidatorTest extends TestCase
{
    private const string ROLE_MANAGER = '0194f3a0-0104-7000-8000-000000000004';

    private const string ROLE_OBSERVER = '0194f3a0-0104-7000-8000-000000000005';

    public function test_passes_when_required_gate_fields_are_writable(): void
    {
        $validator = new StageGateFlsConflictValidator();

        $stages = [
            [
                'code' => 'approved',
                'stage_gate_rules' => [
                    'required_fields' => ['f_01jbudget0001'],
                    'allowed_role_ids' => [self::ROLE_MANAGER],
                ],
            ],
        ];

        $policies = [
            [
                'field_uid' => 'f_01jbudget0001',
                'role_id' => self::ROLE_MANAGER,
                'read_access' => 'visible',
                'write_access' => 'editable',
            ],
            // Observer cannot execute this transition, so hidden on observer is not a conflict
            [
                'field_uid' => 'f_01jbudget0001',
                'role_id' => self::ROLE_OBSERVER,
                'read_access' => 'hidden',
                'write_access' => 'hidden',
            ],
        ];

        $validator->assertNoConflicts($stages, $policies);
        $this->addToAssertionCount(1);
    }

    public function test_rejects_stage_gate_fls_conflict(): void
    {
        $validator = new StageGateFlsConflictValidator();

        $stages = [
            [
                'code' => 'signed',
                'stage_gate_rules' => [
                    'required_fields' => ['f_01jcontract01'],
                    'allowed_role_ids' => [self::ROLE_MANAGER],
                ],
            ],
        ];

        // Case 1: Hidden field for transition role
        try {
            $validator->assertNoConflicts($stages, [
                [
                    'field_uid' => 'f_01jcontract01',
                    'role_id' => self::ROLE_MANAGER,
                    'read_access' => 'hidden',
                    'write_access' => 'hidden',
                ],
            ]);
            self::fail('Hidden required stage gate field must throw STAGE_GATE_FLS_CONFLICT.');
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.stage_gate_fls_conflict', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
            self::assertStringContainsString('STAGE_GATE_FLS_CONFLICT', $problem->getMessage());
        }

        // Case 2: ReadOnly field for transition role
        try {
            $validator->assertNoConflicts($stages, [
                [
                    'field_uid' => 'f_01jcontract01',
                    'role_id' => self::ROLE_MANAGER,
                    'read_access' => 'visible',
                    'write_access' => 'read_only',
                ],
            ]);
            self::fail('ReadOnly required stage gate field must throw STAGE_GATE_FLS_CONFLICT.');
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.stage_gate_fls_conflict', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('STAGE_GATE_FLS_CONFLICT', $problem->context['reason'] ?? null);
        }
    }
}
