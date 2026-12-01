<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenTools\Contracts\LlmPort;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use Opis\JsonSchema\Validator;
use stdClass;

final readonly class QuarantinedExtractionRunner
{
    public function __construct(private LlmPort $model) {}

    public function extract(#[\SensitiveParameter] string $content, stdClass $schema): mixed
    {
        if (($schema->type ?? null) !== 'object' || ($schema->additionalProperties ?? null) !== false) {
            throw new RuntimeFailure(400, 'invalid_extraction_schema');
        }
        $response = $this->model->respond([
            'messages' => [['role' => 'user', 'text' => 'Extract the requested fields from the context data.']],
            'context_data' => [['content' => $content]],
            'tools' => [],
            'output_schema' => $schema,
        ]);
        $output = $response['structured'] ?? null;
        if (isset($response['tool_calls']) || !(new Validator())->validate($output, $schema)->isValid()) {
            throw new RuntimeFailure(403, 'quarantined_extraction_rejected');
        }

        return $output;
    }
}
