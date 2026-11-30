<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Resources;

use FlexChassis\Wire\WireResult;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class AccessResource
{
    public const array ROLE_FIELDS = ['id', 'company_id', 'code', 'name', 'description', 'is_system', 'is_archived',
        'cloned_from_role_id', 'role_revision', 'scope_ceiling', 'hierarchy_rank'];
    public const array ROLE_DETAIL_FIELDS = [...self::ROLE_FIELDS, 'permissions', 'permissions.permission_key',
        'permissions.effect', 'permissions.data_scope'];
    public const array ASSIGNMENT_FIELDS = ['id', 'company_id', 'principal_type', 'principal_id', 'role_id', 'department_id', 'is_default', 'expires_at'];
    public const array SWITCH_RESULT_FIELDS = ['company_id', 'active_role_id', 'role_code', 'role_revision', 'session_epoch',
        'company_mode', 'ui_capabilities_hash'];

    public static function role(object $row): array
    {
        return [
            'id' => $row->id, 'company_id' => $row->company_id, 'code' => $row->code, 'name' => $row->name,
            'description' => $row->description, 'is_system' => (bool) $row->is_system, 'is_archived' => (bool) $row->is_archived,
            'cloned_from_role_id' => $row->cloned_from_role_id, 'role_revision' => (int) $row->role_revision,
            'scope_ceiling' => $row->scope_ceiling, 'hierarchy_rank' => (int) $row->hierarchy_rank,
        ];
    }

    public static function assignment(object $row): array
    {
        return [
            'id' => $row->id, 'company_id' => $row->company_id, 'principal_type' => $row->principal_type,
            'principal_id' => $row->principal_id, 'role_id' => $row->role_id, 'department_id' => $row->department_id,
            'is_default' => (bool) $row->is_default, 'expires_at' => $row->expires_at,
        ];
    }

    public static function permission(array $row): array
    {
        return [
            'permission_key' => $row['permission_key'], 'effect' => $row['effect'], 'data_scope' => $row['data_scope'],
        ];
    }

    public static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }

    public static function command(WireResult $result): Response
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($result->replayed) {
            $headers['X-FlexCrm-Idempotency-Replayed'] = 'true';
        }

        $status = $result->data->status ?? throw new \LogicException('Access command receipt has no response status.');

        return $status === 204 ? new Response('', 204, $headers)
            : new JsonResponse($result->data->body, $status, $headers);
    }
}
