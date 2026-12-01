<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Closure;
use LogicException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class OfficeExecutionScope
{
    private ?OfficePrincipal $current = null;

    public function current(): OfficePrincipal
    {
        return $this->current ?? throw new AccessDeniedHttpException('office_scope_required');
    }

    /** @template T
     *  @param Closure(): T $work
     *  @return T
     */
    public function run(OfficePrincipal $principal, Closure $work): mixed
    {
        if ($this->current !== null) {
            throw new LogicException('An Office execution scope is already active.');
        }
        $this->current = $principal;
        try {
            return $work();
        } finally {
            $this->current = null;
        }
    }
}
