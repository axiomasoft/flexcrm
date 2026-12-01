<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Closure;
use LogicException;

final class ScopedFinancialSessionAdmission implements FinancialSessionAdmission
{
    private ?FinancialAdmissionToken $token = null;

    public function currentToken(string $installationRef): ?FinancialAdmissionToken
    {
        return $this->token?->installationRef === $installationRef ? $this->token : null;
    }

    public function withToken(FinancialAdmissionToken $token, Closure $work): mixed
    {
        if ($this->token !== null) {
            throw new LogicException('Financial admission is already in use by a root operation.');
        }
        $this->token = $token;
        try {
            return $work();
        } finally {
            $this->token = null;
        }
    }
}
