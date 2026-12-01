<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DomainProblemTest extends TestCase
{
    public function test_problem_category_maps_all_eleven_statuses_and_retryability_defaults(): void
    {
        $expected = [
            [ProblemCategory::Validation, 422, false],
            [ProblemCategory::Authentication, 401, false],
            [ProblemCategory::Authorization, 403, false],
            [ProblemCategory::NotFound, 404, false],
            [ProblemCategory::Conflict, 409, false],
            [ProblemCategory::PreconditionFailed, 412, false],
            [ProblemCategory::EntitlementRequired, 402, false],
            [ProblemCategory::RateLimited, 429, true],
            [ProblemCategory::Timeout, 504, true],
            [ProblemCategory::Unavailable, 503, true],
            [ProblemCategory::Internal, 500, false],
        ];

        $this->assertCount(11, ProblemCategory::cases());

        foreach ($expected as [$category, $status, $retryable]) {
            $this->assertSame($status, $category->defaultHttpStatus(), $category->name);
            $this->assertSame($retryable, $category->isDefaultRetryable(), $category->name);
        }
    }

    public function test_domain_problem_preserves_metadata_violations_legacy_code_and_configurable_urn_prefix(): void
    {
        $previous = new RuntimeException('upstream lock');
        $violation = new FieldViolation('/stage_id', 'stage_gate_missing', 'Mandatory field is empty.');

        $problem = new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.deal_stage_gate_failed',
            detail: 'Deal cannot enter target stage.',
            context: ['deal_id' => '0194f3a0-0010-7000-8000-000000000010', 'missing_fields' => ['amount', 'close_date']],
            violations: [$violation],
            retryable: true,
            httpStatusOverride: 409,
            legacyCode: 'CRM_STAGE_GATE_FAILED',
            retryAfterSeconds: 15,
            previous: $previous,
        );

        $this->assertSame(ProblemCategory::Validation, $problem->category);
        $this->assertSame('sales.deal_stage_gate_failed', $problem->errorCode);
        $this->assertSame('Deal cannot enter target stage.', $problem->getMessage());
        $this->assertSame(409, $problem->httpStatus());
        $this->assertSame(409, $problem->getCode());
        $this->assertTrue($problem->isRetryable());
        $this->assertSame('CRM_STAGE_GATE_FAILED', $problem->legacyV1Code());
        $this->assertSame(15, $problem->retryAfterSeconds);
        $this->assertSame($previous, $problem->getPrevious());
        $this->assertSame([$violation], $problem->violations);
        $this->assertSame('/stage_id', $problem->violations[0]->pointer);
        $this->assertSame('stage_gate_missing', $problem->violations[0]->code);
        $this->assertSame('Mandatory field is empty.', $problem->violations[0]->detail);
        $this->assertSame('urn:app:error:sales:deal_stage_gate_failed', $problem->problemType());
        $this->assertSame('urn:flexcrm:error:sales:deal_stage_gate_failed', $problem->problemType('urn:flexcrm:error:'));

        $defaults = new DomainProblem(
            category: ProblemCategory::RateLimited,
            errorCode: 'ai_metering.rate_limit_exceeded',
            detail: 'Too many requests.',
        );
        $this->assertSame(429, $defaults->httpStatus());
        $this->assertTrue($defaults->isRetryable());
        $this->assertNull($defaults->legacyV1Code());
        $this->assertNull($defaults->retryAfterSeconds);
        $this->assertSame([], $defaults->context);
        $this->assertSame([], $defaults->violations);
    }

    public function test_domain_problem_rejects_invalid_error_codes(): void
    {
        $invalidCodes = [
            'Sales.Deal',
            'no_dot',
            'UPPER.case',
            'sales.Deal',
            'a.reason',
            'sales.x',
            '1sales.deal_failed',
            'sales.deal.extra_dot',
            '',
        ];

        foreach ($invalidCodes as $invalidCode) {
            try {
                new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: $invalidCode,
                    detail: 'Invalid error code fixture.',
                );
                $this->fail(sprintf('Expected InvalidArgumentException for errorCode "%s".', $invalidCode));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
