<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Contracts;

interface PatAuthorization
{
    /** Check the account, company, role and every requested ability against the tenant's current authority. */
    public function authorize(string $identity, string $account, string $company, string $role, array $abilities): void;
}
