<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use InvalidArgumentException;

final readonly class ToolDefinition
{
    public function __construct(
        public string $name,
        public string $contractHash,
        public string $feature,
        public string $capability,
        public ToolRisk $risk,
        public string $intentClass,
        public bool $confirmationRequired = false,
    ) {
        if (!preg_match('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name)
            || !preg_match('/\Asha-256:[a-f0-9]{64}\z/', $contractHash)
            || !self::exactCapability($capability)
            || (!self::exactCapability($feature) && !preg_match('/\A(?:plan|app|addon|pack):[a-z][a-z0-9_]+\z/', $feature))
            || !preg_match('/\A[a-z][a-z0-9_.]{0,95}\z/', $intentClass)) {
            throw new InvalidArgumentException('Invalid registered tool definition.');
        }
    }

    public static function exactCapability(string $value): bool
    {
        return strlen($value) <= 96 && preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+\z/', $value) === 1;
    }
}
