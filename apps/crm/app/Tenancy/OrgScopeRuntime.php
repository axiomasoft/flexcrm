<?php

declare(strict_types=1);

namespace App\Tenancy;

use Closure;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\RuntimePoisoned;

/** Exposes unrecoverable frame cleanup failures as runtime poison. */
final readonly class OrgScopeRuntime implements TenantRuntime
{
    public function __construct(private TenantRuntime $runtime) {}

    public function current(): ContextState
    {
        return $this->runtime->current();
    }

    public function enter(Selection $selection, Purpose $purpose): FrameToken
    {
        try {
            return $this->runtime->enter($selection, $purpose);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }

    public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
    {
        try {
            return $this->runtime->run($selection, $purpose, $callback);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            // The callback may itself have thrown this type. Confirm that this runtime is poisoned.
            $this->runtime->current();
            throw $failure;
        }
    }

    public function restore(FrameToken $token): void
    {
        try {
            $this->runtime->restore($token);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }
}
