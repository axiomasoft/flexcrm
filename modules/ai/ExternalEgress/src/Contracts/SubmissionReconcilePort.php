<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Contracts;

use FlexChassis\Wire\Server\WireCall;

interface SubmissionReconcilePort
{
    /** Return a confirmed provider disposition, or unknown_reconcile when evidence is insufficient. */
    public function reconcile(WireCall $call, string $permit): string;
}
