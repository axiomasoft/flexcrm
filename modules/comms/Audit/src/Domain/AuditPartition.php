<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AuditPartition
{
    public DateTimeImmutable $from;
    public DateTimeImmutable $to;

    public function __construct(public string $name)
    {
        if (preg_match('/\Asys_audit_log_([0-9]{4})_(0[1-9]|1[0-2])\z/', $name, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid audit partition name.');
        }
        $this->from = new DateTimeImmutable($parts[1].'-'.$parts[2].'-01T00:00:00Z');
        $this->to = $this->from->modify('+1 month');
    }

    public static function forDate(DateTimeImmutable $date): self
    {
        return new self('sys_audit_log_'.$date->setTimezone(new DateTimeZone('UTC'))->format('Y_m'));
    }
}
