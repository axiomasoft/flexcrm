<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

/**
 * Result of `ViewAstFlsSanitizer`: sanitized query spec plus fields requiring FLS masking.
 */
final readonly class SanitizedViewQuery
{
    /**
     * @param list<string> $maskedFields
     * @param list<string> $strippedHiddenFields
     */
    public function __construct(
        public FilterQuerySpec $spec,
        public array $maskedFields = [],
        public array $strippedHiddenFields = [],
    ) {}
}
