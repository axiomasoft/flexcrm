<?php

declare(strict_types=1);

namespace FlexCrm\Central\Tenancy;

use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Enums\IsolationMode;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;

final class CentralContextResolver implements ContextResolver
{
    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        if ($selection->mode !== IsolationMode::Central
            || $selection->identity !== null
            || $selection->expectedBinding !== null
            || $selection->expectedProfile->id !== 'central'
            || $selection->expectedProfile->version !== 1
            || $selection->extensions !== []) {
            throw new ContextDenied();
        }

        return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
    }
}
