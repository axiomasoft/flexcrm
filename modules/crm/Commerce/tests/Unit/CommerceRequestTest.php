<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Presentation\Http\Requests\CommerceRequest;
use PHPUnit\Framework\TestCase;

final class CommerceRequestTest extends TestCase
{
    public function test_quote_input_rejects_fractional_representation_of_integer_money(): void
    {
        $request = CommerceRequest::create('/api/v1/commerce/quotes', 'POST',
            server: ['CONTENT_TYPE' => 'application/json'], content: '{"lines":[{"unit_price_minor":100.0}]}');

        $this->expectException(DomainProblem::class);
        $request->dataFor('quotes', 'request');
    }

    public function test_patch_cannot_override_store_through_mutation_payload(): void
    {
        $request = CommerceRequest::create('/api/v1/commerce/products/019a0000-0000-7000-8000-000000000001', 'PATCH',
            server: ['CONTENT_TYPE' => 'application/json'], content: '{"store_id":"019a0000-0000-7000-8000-000000000002"}');

        $this->expectException(DomainProblem::class);
        $request->dataFor('products', 'update');
    }
}
