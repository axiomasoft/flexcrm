<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Review;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Data\Page;
use Vaulter\EditorPro\Review\Data\StructuralSuggestionInput;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;

interface ReviewSuggestions
{
    /** @return Page<TextSuggestion> */
    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page;

    public function propose(ScopeContext $scope, Authorizable $actor, string $node, TextSuggestionInput|StructuralSuggestionInput $input): TextSuggestion;

    public function decide(
        ScopeContext $scope, Authorizable $actor, string $node, string $id, int $generation, int $version, string $command, bool $accept,
    ): TextSuggestion;
}
