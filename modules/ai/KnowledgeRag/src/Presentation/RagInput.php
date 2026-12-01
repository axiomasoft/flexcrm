<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Presentation;

use FlexChassis\Wire\Signing\WireContext;
use InvalidArgumentException;
use stdClass;

final class RagInput
{
    public static function search(stdClass $body): void
    {
        $filters = property_exists($body, 'source_filters') ? $body->source_filters : new stdClass();
        $limit = property_exists($body, 'top_k') ? $body->top_k : 10;
        $catalogs = property_exists($body, 'include_catalogs') ? $body->include_catalogs : false;
        if (array_diff(array_keys(get_object_vars($body)), ['query_text', 'top_k', 'include_catalogs', 'source_filters']) !== []
            || !is_string($body->query_text ?? null) || trim($body->query_text) === '' || mb_strlen($body->query_text, 'UTF-8') > 1024
            || !is_int($limit) || $limit < 1 || $limit > 20
            || !is_bool($catalogs) || !$filters instanceof stdClass
            || array_diff(array_keys(get_object_vars($filters)), ['folder']) !== []
            || (property_exists($filters, 'folder') && (!is_string($filters->folder)
                || !preg_match('/\A[a-zA-Z0-9_]{1,64}(?:\.[a-zA-Z0-9_]{1,64}){0,15}\z/', $filters->folder)))) {
            throw new InvalidArgumentException('Invalid search payload.');
        }
    }

    public static function mount(stdClass $body): void
    {
        if (count(get_object_vars($body)) !== 1 || !is_string($body->catalog_code ?? null)
            || !preg_match('/\A[a-z0-9_][a-z0-9_.-]{0,63}\z/', $body->catalog_code)) {
            throw new InvalidArgumentException('Invalid mount payload.');
        }
    }

    public static function erasure(stdClass $body): void
    {
        if (count(get_object_vars($body)) !== 3 || !is_string($body->erasure_job_id ?? null)
            || !preg_match(WireContext::UUID_V7, $body->erasure_job_id)
            || !is_string($body->subject_erasure_hmac ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $body->subject_erasure_hmac)
            || !is_array($body->source_refs ?? null) || count($body->source_refs) > 200) {
            throw new InvalidArgumentException('Invalid erasure payload.');
        }
        foreach ($body->source_refs as $ref) {
            if (!$ref instanceof stdClass || count(get_object_vars($ref)) !== 2
                || !in_array($ref->source_system ?? null, ['vaulter', 'crm', 'chatom', 'soc', 'tsk'], true)
                || !is_string($ref->source_entity_id ?? null) || !preg_match(WireContext::UUID_V7, $ref->source_entity_id)) {
                throw new InvalidArgumentException('Invalid erasure source.');
            }
        }
    }
}
