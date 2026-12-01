<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use DocumentVault\Infrastructure\Vaulter\FlexCrmSubjectEnumerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\Drive\Access\ValueObjects\Subject;

final readonly class RequireProjectedSubjects implements SubjectEnumerator
{
    public function __construct(private FlexCrmSubjectEnumerator $enumerator) {}

    public function subjectsFor(Authorizable $actor): array
    {
        $subjects = $this->enumerator->subjectsFor($actor);
        // The upstream driver always prepends the model subject. Refuse an
        // unverified projection or a model alias that would add another identity.
        if ($subjects === [] || ($actor instanceof Model && !Subject::ofModel($actor)->equals($subjects[0]))) {
            throw new AuthorizationException('Vault actor identity is unavailable.');
        }

        return $subjects;
    }
}
