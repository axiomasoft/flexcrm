<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class OrgResource extends JsonResource
{
    public const array COMPANY = ['id', 'parent_id', 'path_ltree', 'kind', 'name', 'short_name', 'is_holding_root', 'is_primary', 'is_read_only'];
    public const array DEPARTMENT = ['id', 'company_id', 'parent_id', 'path_ltree', 'name', 'code', 'head_user_id', 'sort_order'];
    public const array USER = ['id', 'full_name', 'status'];
    public const array PROFILE = ['id', 'email', 'full_name', 'avatar_url', 'locale', 'timezone', 'profile_version'];
    public const array SEARCH = ['id', 'type', 'display_name', 'company_name', 'department_name', 'snippet'];

    public function __construct(array $resource, private readonly array $fields)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return array_intersect_key($this->resource, array_fill_keys($this->fields, true));
    }
}
