<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use InvalidArgumentException;

final readonly class MeteringRequest
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public MeteringScope $scope,
        public string $digest,
        public WireDeadlineBudget $deadline,
        public array $input,
        public ?string $idempotencyKey = null,
    ) {}

    public function attempt(): string
    {
        return $this->text('attempt_key', '/\A[A-Za-z0-9:._-]{1,96}\z/');
    }

    public function reservation(): string
    {
        return $this->text('reservation_id', '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/');
    }

    public function fence(): int
    {
        $fence = $this->input['dispatch_fence'] ?? null;
        if (!is_int($fence) || $fence < 1 || $fence > 9_007_199_254_740_991) {
            throw new InvalidArgumentException('Invalid dispatch fence.');
        }

        return $fence;
    }

    public function lease(): DateTimeImmutable
    {
        $value = $this->text('lease_until', '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/');
        $date = new DateTimeImmutable($value);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid reservation lease.');
        }

        return $date;
    }

    public function sha256(string $key): string
    {
        return $this->text($key, '/\A[a-f0-9]{64}\z/');
    }

    private function text(string $key, string $pattern): string
    {
        $value = $this->input[$key] ?? null;
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException('Invalid metering field.');
        }

        return $value;
    }
}
