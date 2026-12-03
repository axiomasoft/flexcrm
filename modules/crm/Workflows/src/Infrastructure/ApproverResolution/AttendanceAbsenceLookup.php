<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\ApproverResolution;

use DateTimeImmutable;
use FlexCrm\Modules\Workflows\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use Illuminate\Contracts\Container\Container;
use LogicException;

final readonly class AttendanceAbsenceLookup implements AbsenceLookup
{
    private const string PORT = 'FlexCrm\\Modules\\Attendance\\Contracts\\AbsenceLookupPort';

    public function __construct(private Container $container) {}

    public function available(): bool
    {
        return $this->container->bound(self::PORT);
    }

    public function active(string $company, string $user, DateTimeImmutable $at): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $port = $this->container->make(self::PORT);
        $absences = $port->findActiveAbsences($company, $user, $at);
        foreach ($absences as $absence) {
            $id = $absence['id'] ?? null;
            $deputy = $absence['deputy_id'] ?? null;
            if (!ApprovalSpec::uuid($id) || ($deputy !== null && !ApprovalSpec::uuid($deputy))) {
                throw new LogicException('Attendance returned an invalid absence.');
            }

            return ['id' => $id, 'deputy_id' => $deputy];
        }

        return null;
    }
}
