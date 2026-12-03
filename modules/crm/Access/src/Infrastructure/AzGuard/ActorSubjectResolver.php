<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Database\Eloquent\Model;

/**
 * Live `AzGuard\Contracts\Subjects\SubjectResolver` projecting FlexCRM actors into `SubjectRef`
 * and hydrating `FlexCrmActorSubject` models while strictly separating internal employees (`user`)
 * from `per_seat_standalone` external collaborators (`external_user`) (`S05 §2.1`, `S11`).
 */
final readonly class ActorSubjectResolver implements SubjectResolver
{
    /**
     * @param ?Closure(SubjectRef): ?FlexCrmActorSubject $modelLoader Optional DB/repository hydrator
     */
    public function __construct(
        private ?Closure $modelLoader = null,
    ) {}

    public function resolve(mixed $subject): SubjectRef
    {
        if ($subject instanceof SubjectRef) {
            return $subject;
        }

        if ($subject instanceof AzGuardSubject) {
            return $subject->azguardRef();
        }

        if ($subject instanceof Model) {
            $id = (string) $subject->getKey();
            if ($id === '') {
                throw self::unresolvableSubject('Subject model has an empty primary key.');
            }

            $seatKind = $subject->getAttribute('seat_kind');
            $type = $seatKind === FlexCrmActorSubject::SEAT_KIND_EXTERNAL_COLLABORATOR
                ? 'external_user'
                : ($subject->getMorphClass() !== '' ? $subject->getMorphClass() : 'user');

            return SubjectRef::of($type, $id);
        }

        if (is_array($subject)) {
            $id = $subject['user_id'] ?? $subject['actor_id'] ?? $subject['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw self::unresolvableSubject('Actor array payload is missing user_id/actor_id.');
            }

            $seatKind = $subject['seat_kind'] ?? FlexCrmActorSubject::SEAT_KIND_INTERNAL_EMPLOYEE;
            $type = $seatKind === FlexCrmActorSubject::SEAT_KIND_EXTERNAL_COLLABORATOR
                ? 'external_user'
                : (is_string($subject['principal_type'] ?? null) && $subject['principal_type'] !== ''
                    ? $subject['principal_type']
                    : 'user');

            return SubjectRef::of($type, $id);
        }

        if (is_object($subject)) {
            $id = $this->readStringProperty($subject, ['userId', 'user_id', 'actorId', 'actor_id', 'id']);
            if ($id === null) {
                throw self::unresolvableSubject(sprintf('Cannot resolve subject identifier from %s.', $subject::class));
            }

            $seatKind = $this->readStringProperty($subject, ['seatKind', 'seat_kind']);
            $type = $seatKind === FlexCrmActorSubject::SEAT_KIND_EXTERNAL_COLLABORATOR
                ? 'external_user'
                : ($this->readStringProperty($subject, ['principalType', 'principal_type']) ?? 'user');

            return SubjectRef::of($type, $id);
        }

        throw self::unresolvableSubject('Unsupported subject type for AzGuard resolution.');
    }

    public function model(SubjectRef $ref): ?Model
    {
        if ($this->modelLoader !== null) {
            return ($this->modelLoader)($ref);
        }

        return match ($ref->type()) {
            'external_user' => FlexCrmActorSubject::forExternalCollaborator($ref->id()),
            'user' => FlexCrmActorSubject::forInternalEmployee($ref->id()),
            default => null,
        };
    }

    /**
     * @param list<string> $properties
     */
    private function readStringProperty(object $object, array $properties): ?string
    {
        foreach ($properties as $property) {
            if (isset($object->{$property}) && is_string($object->{$property}) && $object->{$property} !== '') {
                return $object->{$property};
            }
        }

        return null;
    }

    private static function unresolvableSubject(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: 'access.subject_unresolvable',
            detail: $detail,
        );
    }
}
