<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use Packman\Panels\Exceptions\SavedViews\SavedViewException;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewField;
use Packman\Panels\SavedViews\Data\ViewSchema;

final readonly class CrmViewSchemaProvider implements ViewSchemaProvider
{
    public function __construct(private AccessPipelinePort $authority) {}

    public function schema(ViewContext $context, string $entityHandle): ViewSchema
    {
        $target = match (true) {
            $entityHandle === 'tsk.task' => SavedViewTarget::Task,
            preg_match('/\Asp\.[a-z][a-z0-9_]{0,62}\z/', $entityHandle) === 1 => SavedViewTarget::ProcessRecord,
            default => throw SavedViewException::invalid(),
        };
        $columns = $target->fields();
        $grant = $this->authority->prepare($entityHandle.'.view', array_keys($columns), collection: true);
        if ($grant->accountId !== $context->tenant->id() || $grant->actorId !== $context->actorId) {
            throw SavedViewException::denied();
        }
        $fields = [];
        foreach ($columns as $field => $type) {
            $visible = $grant->fields->mode($field)->rank() >= FieldPolicyMode::ReadOnly->rank()
                && !$grant->fields->hasChildren($field);
            $fields[] = new ViewField($field, $type, ['eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'in', 'is_null'],
                $visible, $visible, $visible, $visible, $field);
        }

        return new ViewSchema('crm.saved-view/1', $entityHandle, $fields);
    }
}
