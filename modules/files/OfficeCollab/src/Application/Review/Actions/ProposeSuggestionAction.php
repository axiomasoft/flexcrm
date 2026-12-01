<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Review\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\EditorPro\Review\Data\StructuralSuggestionInput;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;

final readonly class ProposeSuggestionAction
{
    public function __construct(private ReviewSuggestions $suggestions) {}

    /** @param array<string, mixed> $data */
    public function execute(ScopeContext $scope, Authorizable $actor, string $node, array $data): TextSuggestion
    {
        $base = [$data['id'], $data['group_id'] ?? $data['id'], (int) $data['generation'], (int) $data['base_position'],
            (int) $data['schema_version']];
        $input = $data['kind'] === 'text'
            ? new TextSuggestionInput(
                ...[...$base, $data['block_id'], (int) $data['from_utf16'], (int) $data['to_utf16'],
                    $data['before'] ?? '', $data['after'] ?? ''],
            )
            : new StructuralSuggestionInput(
                ...[...$base, $data['kind'], $data['block_id'], $data['selector'] ?? [], $data['payload'] ?? []],
            );

        return $this->suggestions->propose($scope, $actor, $node, $input);
    }
}
