<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use stdClass;

final readonly class TemplateDefinition
{
    /** @param list<string> $variables */
    private function __construct(
        public string $code,
        public string $title,
        public TemplateEngine $engine,
        public string $entityScope,
        public string $node,
        public string $revision,
        public array $variables,
    ) {}

    public static function fromObject(stdClass $input): self
    {
        $code = $input->code ?? null;
        $title = $input->title ?? null;
        $engine = is_string($input->engine ?? null) ? TemplateEngine::tryFrom($input->engine) : null;
        $entity = $input->entity_scope ?? null;
        $variables = $input->schema_variables ?? [];
        if (!is_string($code) || preg_match('/\A[a-z0-9][a-z0-9_.-]{0,95}\z/', $code) !== 1
            || !is_string($title) || trim($title) === '' || strlen($title) > 400
            || $engine === null || !is_string($entity) || preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $entity) !== 1
            || !is_array($variables) || count($variables) > 200) {
            throw DocumentTemplatesProblems::fromCode('invalid_template');
        }
        foreach ($variables as $variable) {
            if (!is_string($variable) || preg_match('/\A[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*\z/', $variable) !== 1) {
                throw DocumentTemplatesProblems::fromCode('invalid_template');
            }
        }

        return new self($code, $title, $engine, $entity, RenderRequestDto::uuid($input->source_node_id ?? null),
            RenderRequestDto::uuid($input->source_revision_id ?? null), array_values(array_unique($variables)));
    }
}
