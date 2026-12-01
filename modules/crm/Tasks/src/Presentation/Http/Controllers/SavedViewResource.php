<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Panels\SavedViews\Data\SavedViewRef;

final class SavedViewResource extends JsonResource
{
    public function __construct(SavedViewRef $view)
    {
        parent::__construct($view);
    }

    public function toArray(Request $request): array
    {
        /** @var SavedViewRef $view */
        $view = $this->resource;

        return [
            'id' => $view->id,
            'entity_handle' => $view->scope->entityHandle,
            'kind' => $view->kind,
            'shared' => $view->scope->ownerId === null,
            'revision' => $view->revision,
            'is_default' => $view->isDefault,
        ];
    }
}
