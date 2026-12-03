<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Presentation\Api\Requests;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Wire\Jcs\StreamingJsonLexer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\SmartProcesses\Domain\SmartProcess\EntityBlueprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewCursor;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Data\SavedQuery;

final class SmartProcessRequest
{
    public static function body(Request $request): array
    {
        return self::json($request->getContent() ?: '{}');
    }

    public static function record(Request $request, bool $create): array
    {
        $input = self::body($request);
        $allowed = $create ? ['title', 'data'] : ['version', 'title', 'data'];
        $title = $input['title'] ?? null;
        if (array_diff(array_keys($input), $allowed) !== []
            || (($create || array_key_exists('title', $input)) && (!is_string($title) || trim($title) === ''
                || mb_strlen($title) > 255 || str_contains($title, "\0")))
            || (array_key_exists('data', $input) && !is_array($input['data']))) {
            throw self::invalid();
        }
        if (!$create) {
            self::version($input);
            if (count($input) < 2) {
                throw self::invalid();
            }
        }

        return $input;
    }

    public static function version(array $input): int
    {
        $version = $input['version'] ?? null;
        if (!is_int($version) || $version < 1 || $version >= 2147483647) {
            throw self::invalid();
        }

        return $version;
    }

    public static function listing(Request $request): array
    {
        $query = $request->query();
        if (array_diff(array_keys($query), ['view', 'cursor', 'limit', 'search_field', 'search']) !== []) {
            throw self::invalid();
        }
        $view = self::json($query['view'] ?? '{}');
        $sort = $view['sort'] ?? [];
        $filters = $view['filters'] ?? ['op' => 'and', 'args' => []];
        if (array_diff(array_keys($view), ['filters', 'sort']) !== [] || !is_array($sort) || !array_is_list($sort) || !is_array($filters)
            || ($filters !== [] && array_is_list($filters))) {
            throw self::invalid();
        }
        foreach ($sort as $column) {
            if (!is_array($column) || !is_string($column['field'] ?? null) || !in_array($column['direction'] ?? null, ['asc', 'desc'], true)) {
                throw self::invalid();
            }
        }
        $cursor = isset($query['cursor']) ? self::cursor($query['cursor']) : null;
        $limit = $query['limit'] ?? '50';
        if (!is_string($limit) || preg_match('/\A[1-9][0-9]{0,2}\z/', $limit) !== 1 || (int) $limit > 100) {
            throw self::invalid();
        }
        $search = null;
        if (isset($query['search_field']) || isset($query['search'])) {
            $field = $query['search_field'] ?? null;
            $term = $query['search'] ?? null;
            if (!EntityBlueprint::slug($field) || !is_string($term) || !mb_check_encoding($term, 'UTF-8')
                || str_contains($term, "\0") || mb_strlen($term) < 3 || mb_strlen($term) > 255) {
                throw self::invalid();
            }
            $search = [$field, $term];
        }

        return [new SavedQuery('crm.saved-view/1', JsonDocuments::capture($filters), $sort, [], null), $cursor, (int) $limit, $search];
    }

    private static function cursor(mixed $raw): SavedViewCursor
    {
        $cursor = self::json($raw);
        if (array_diff(array_keys($cursor), ['id', 'values', 'phase']) !== []
            || !CustomFieldValidator::uuid($cursor['id'] ?? null)
            || !in_array($cursor['phase'] ?? null, ['non_null', 'null'], true)
            || !is_array($cursor['values'] ?? null) || !array_is_list($cursor['values'])) {
            throw self::invalid();
        }

        return new SavedViewCursor($cursor['phase'], $cursor['id'], $cursor['values']);
    }

    private static function json(mixed $raw): array
    {
        if (!is_string($raw) || strlen($raw) > 262144 || !str_starts_with(ltrim($raw), '{')) {
            throw self::invalid();
        }
        try {
            // Validate duplicate keys and Unicode without int-to-float conversion in the decoded document.
            StreamingJsonLexer::scan($raw);
            $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            ZeroFloatAssertion::assertNoFloatsRecursive($value);
        } catch (InvalidArgumentException|JsonException|WireError) {
            throw self::invalid();
        }

        return $value;
    }

    private static function invalid(): DomainProblem
    {
        return SmartProcessesProblems::fromCode('validation_failed');
    }
}
