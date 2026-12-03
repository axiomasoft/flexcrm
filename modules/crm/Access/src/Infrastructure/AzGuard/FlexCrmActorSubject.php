<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Concerns\Subjects\HasAzGuard;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Kernel\Identity\SubjectRef;
use Illuminate\Database\Eloquent\Model;

/**
 * Live `AzGuard\Contracts\Subjects\AzGuardSubject` projecting FlexCRM `SecurityActor` into AzGuard
 * while distinguishing internal employees (`internal_employee`) from `per_seat_standalone` external
 * collaborators (`external_collaborator`) (`ADR-N20`, `S05 §2.1`).
 */
final class FlexCrmActorSubject extends Model implements AzGuardSubject
{
    use HasAzGuard;

    public const string SEAT_KIND_INTERNAL_EMPLOYEE = 'internal_employee';
    public const string SEAT_KIND_EXTERNAL_COLLABORATOR = 'external_collaborator';

    protected $table = 'org.memberships';
    protected $connection = 'tenant';
    protected $keyType = 'string';
    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = [
        'id',
        'account_id',
        'company_id',
        'seat_kind',
        'active_role_id',
    ];

    public static function forInternalEmployee(string $userId, ?string $accountId = null, ?string $companyId = null): self
    {
        $subject = new self();
        $subject->forceFill([
            'id' => $userId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'seat_kind' => self::SEAT_KIND_INTERNAL_EMPLOYEE,
        ]);
        $subject->exists = true;

        return $subject;
    }

    public static function forExternalCollaborator(string $userId, ?string $accountId = null, ?string $companyId = null): self
    {
        $subject = new self();
        $subject->forceFill([
            'id' => $userId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'seat_kind' => self::SEAT_KIND_EXTERNAL_COLLABORATOR,
        ]);
        $subject->exists = true;

        return $subject;
    }

    public function seatKind(): string
    {
        $raw = $this->getAttribute('seat_kind');

        return $raw === self::SEAT_KIND_EXTERNAL_COLLABORATOR
            ? self::SEAT_KIND_EXTERNAL_COLLABORATOR
            : self::SEAT_KIND_INTERNAL_EMPLOYEE;
    }

    public function isExternalCollaborator(): bool
    {
        return $this->seatKind() === self::SEAT_KIND_EXTERNAL_COLLABORATOR;
    }

    public function isInternalEmployee(): bool
    {
        return !$this->isExternalCollaborator();
    }

    public function requiresStandaloneAppSeat(): bool
    {
        return $this->isExternalCollaborator();
    }

    public function getMorphClass(): string
    {
        return $this->isExternalCollaborator() ? 'external_user' : 'user';
    }

    public function azguardDefaultPanel(): ?string
    {
        return 'crm';
    }

    public function azguardRef(): SubjectRef
    {
        return SubjectRef::of($this->getMorphClass(), (string) $this->getKey());
    }
}
