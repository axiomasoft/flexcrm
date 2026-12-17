<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface SerializableOrgTransaction extends OrgTransaction
{
    /** Run a new owner transaction. A caller must prepare remote authority before entering. */
    public function runSerializable(callable $fn): mixed;
}
