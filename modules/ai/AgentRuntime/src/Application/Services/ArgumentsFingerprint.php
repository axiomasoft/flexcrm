<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure, ToolDefinition};
use JsonException;
use stdClass;

final readonly class ArgumentsFingerprint
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function parse(#[\SensitiveParameter] string $json): stdClass
    {
        try {
            $args = json_decode($this->jcs->canonicalize($json, zeroFloat: true), depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (WireError|JsonException) {
            throw new RuntimeFailure(400, 'invalid_tool_arguments');
        }

        return $args instanceof stdClass ? $args : throw new RuntimeFailure(400, 'invalid_tool_arguments');
    }

    public function of(RunContext $run, ToolDefinition $tool, #[\SensitiveParameter] stdClass $arguments): string
    {
        $json = json_encode([$tool->name, $tool->contractHash, $run->initiator->company(), $run->initiator->actor(),
            $run->initiator->role(), $arguments], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return 'sha-256:'.hash('sha256', $this->jcs->canonicalize($json, zeroFloat: true));
    }

    public function assertKey(string $key): void
    {
        if (!preg_match('/\Aat1:[A-Za-z0-9_-]{8,128}\z/', $key)) {
            throw new RuntimeFailure(400, 'invalid_idempotency_key');
        }
    }
}
