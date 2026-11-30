<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application;

use Closure;
use LogicException;

final class AuthorityContext
{
    private ?AuthorityGrant $grant = null;

    public function current(): ?AuthorityGrant
    {
        return $this->grant;
    }

    /** @template T
     * @param Closure(): T $action
     * @return T
     */
    public function withVerifiedGrant(AuthorityGrant $grant, Closure $action): mixed
    {
        if ($this->grant !== null) {
            throw new LogicException('An entitlement action already has a verified authority grant.');
        }

        $this->grant = $grant;
        try {
            return $action();
        } finally {
            $this->grant = null;
        }
    }
}
