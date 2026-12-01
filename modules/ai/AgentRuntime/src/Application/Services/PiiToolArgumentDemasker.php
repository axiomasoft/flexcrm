<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure};
use stdClass;

final readonly class PiiToolArgumentDemasker
{
    public function __construct(private PiiMaskingGateway $pii) {}

    public function demask(RunContext $run, #[\SensitiveParameter] stdClass $arguments): stdClass
    {
        return $this->value($run, $arguments);
    }

    private function value(RunContext $run, #[\SensitiveParameter] mixed $value): mixed
    {
        if ($value instanceof stdClass || is_array($value)) {
            $result = [];
            foreach ($value as $key => $child) {
                if (is_string($key) && str_contains($key, '[[PII:')) {
                    throw new RuntimeFailure(400, 'unknown_pii_placeholder');
                }
                $result[$key] = $this->value($run, $child);
            }

            return $value instanceof stdClass ? (object) $result : $result;
        }
        if (!is_string($value) || !str_contains($value, '[[PII:')) {
            return $value;
        }
        if (str_contains(preg_replace(PiiMaskingGateway::TOKEN, '', $value) ?? '', '[[PII:')) {
            throw new RuntimeFailure(400, 'unknown_pii_placeholder');
        }

        return preg_replace_callback(PiiMaskingGateway::TOKEN, fn (array $match): string =>
            $this->pii->resolve($run, $match[1], $match[2], $match[3] ?? null)
                ?? throw new RuntimeFailure(400, 'unknown_pii_placeholder'), $value);
    }
}
