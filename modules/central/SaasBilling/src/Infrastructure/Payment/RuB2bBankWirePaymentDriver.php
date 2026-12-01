<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Payment;

use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\ProviderLookupState;

final class RuB2bBankWirePaymentDriver extends RuPspPaymentDriver
{
    public const string DRIVER = 'ru_b2b_bank_wire';

    protected function dispatch(DriverRequest $request, EffectKind $kind): ProviderLookupResult
    {
        $this->credentials->assertAdmitted($request->binding->scope, effect: true);

        // Settlement is initiated by the customer at their bank and observed through statements.
        return new ProviderLookupResult(ProviderLookupState::Unsupported, null, null, null, 'bank_wire_observation_only', null);
    }
}
