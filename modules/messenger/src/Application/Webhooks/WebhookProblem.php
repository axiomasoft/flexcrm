<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks;

final class WebhookProblem extends \RuntimeException
{
    public function __construct(public readonly int $status, string $code)
    {
        parent::__construct($code);
    }
}
