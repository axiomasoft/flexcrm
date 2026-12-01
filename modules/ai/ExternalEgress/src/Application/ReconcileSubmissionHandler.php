<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Application;

use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\ExternalEgress\Contracts\SubmissionReconcilePort;
use InvalidArgumentException;

final readonly class ReconcileSubmissionHandler
{
    public function __construct(private SubmissionReconcilePort $reconciler) {}

    public function execute(WireCall $call, array $input): array
    {
        $permit = $input['permit_id'] ?? null;
        if (!is_string($permit) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $permit) !== 1) {
            throw new InvalidArgumentException('A permit identifier is required.');
        }
        return ['status' => $this->reconciler->reconcile($call, $permit)];
    }
}
