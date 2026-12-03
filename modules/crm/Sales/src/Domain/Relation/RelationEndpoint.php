<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Relation;

use FlexCrm\Modules\Sales\Contracts\CrmProblem;

final readonly class RelationEndpoint
{
    public function __construct(public string $type, public string $id)
    {
        if (!in_array($type, ['request', 'lead', 'deal', 'company', 'contact'], true)
            || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id) !== 1) {
            throw CrmProblem::invalidInput();
        }
    }
}
