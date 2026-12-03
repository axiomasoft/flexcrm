<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Security;

use Closure;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Bridges `AccessPipeline` / `ResolvedFieldPolicy` to `SavedViews` `FieldAccessMode` map.
 * Fails closed to `FieldAccessMode::HIDDEN` when no policy resolver is bound.
 */
final readonly class AccessFieldPolicyResolver implements FieldPolicyResolver
{
    /**
     * @param (Closure(): ?AccessPipeline)|AccessPipeline|null $accessPipeline
     */
    public function __construct(
        private Closure|AccessPipeline|null $accessPipeline = null,
    ) {}

    public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array
    {
        $pipeline = $this->accessPipeline instanceof Closure
            ? ($this->accessPipeline)()
            : $this->accessPipeline;

        if (! $pipeline instanceof AccessPipeline) {
            $fallback = [];
            foreach ($fields as $field) {
                $fallback[$field] = FieldAccessMode::HIDDEN;
            }

            return $fallback;
        }

        $grant = $pipeline->prepare($entityType->value.'.view', $fields, collection: true);
        $resolved = [];

        foreach ($fields as $field) {
            $mode = $grant->fields->mode($field);
            $resolved[$field] = match ($mode) {
                FieldPolicyMode::ReadWrite => FieldAccessMode::EDITABLE,
                FieldPolicyMode::ReadOnly => FieldAccessMode::READ_ONLY,
                FieldPolicyMode::Masked => FieldAccessMode::MASKED,
                FieldPolicyMode::Hidden => FieldAccessMode::HIDDEN,
            };
        }

        return $resolved;
    }
}
