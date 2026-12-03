<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

/**
 * Query AST FLS enforcement mode (`ADR-N19`).
 */
enum FlsQuerySanitizeMode: string
{
    /**
     * Ad-hoc query or filter/view authoring: reject with 403 on any Hidden field in filter or sort.
     */
    case DirectReject403 = 'direct_reject_403';

    /**
     * Executing an existing shared view: strip Hidden predicates/sorts/columns and mask Masked fields.
     */
    case SanitizeForSharedView = 'sanitize_for_shared_view';
}
