<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Security;

use Monolog\LogRecord;

final class AgentTelemetryProjection
{
    /** Use only these attributes in Monolog records or OTel spans emitted from the agent boundary.
     * @return array<string, int|bool>
     */
    public function attributes(#[\SensitiveParameter] array $fields): array
    {
        return array_filter(array_intersect_key($fields, array_flip([
            'http_status', 'duration_ms', 'token_count', 'replayed', 'rf_local',
        ])), static fn (mixed $value): bool => is_int($value) || is_bool($value));
    }

    public function __invoke(#[\SensitiveParameter] LogRecord $record): LogRecord
    {
        return $record->with(message: 'ai.agent_runtime', context: $this->attributes($record->context), extra: []);
    }
}
