<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Requests;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use Illuminate\Http\Request;
use LogicException;

final class RoleMutationInput
{
    public static function parse(Request $request, string $operation): array
    {
        $input = get_object_vars(json_decode(AccessRequestReader::body($request), flags: JSON_THROW_ON_ERROR));
        switch ($operation) {
            case 'clone':
                AccessCheckInput::keys($input, ['code', 'name'], ['scope_ceiling']);
                if (!is_string($input['code']) || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $input['code']) !== 1
                    || !is_string($input['name']) || trim($input['name']) === '' || mb_strlen($input['name']) > 160) {
                    throw AccessControlProblems::fromCode('validation_failed', 422);
                }
                break;
            case 'permissions':
                AccessCheckInput::keys($input, ['permissions'], ['scope_ceiling']);
                if (!is_array($input['permissions']) || !array_is_list($input['permissions']) || count($input['permissions']) > 500) {
                    throw AccessControlProblems::fromCode('validation_failed', 422);
                }
                $permissions = [];
                foreach ($input['permissions'] as $grant) {
                    $permission = PermissionGrantInput::parse($grant);
                    if (isset($permissions[$permission['permission_key']])) {
                        throw AccessControlProblems::fromCode('validation_failed', 422);
                    }
                    $permissions[$permission['permission_key']] = $permission;
                }
                $input['permissions'] = array_values($permissions);
                break;
            case 'grant':
                AccessCheckInput::keys($input, ['role_id', 'user_id'], ['department_id', 'is_default']);
                AccessRequestReader::id($input['role_id']);
                AccessRequestReader::id($input['user_id']);
                if (isset($input['department_id'])) {
                    AccessRequestReader::id($input['department_id']);
                }
                if (array_key_exists('is_default', $input) && !is_bool($input['is_default'])) {
                    throw AccessControlProblems::fromCode('validation_failed', 422);
                }
                break;
            case 'switch':
                AccessCheckInput::keys($input, ['company_id', 'role_id']);
                AccessRequestReader::id($input['company_id']);
                AccessRequestReader::id($input['role_id']);
                break;
            case 'archive':
            case 'revoke':
                AccessCheckInput::keys($input, []);
                break;
            default:
                throw new LogicException('Unknown access mutation.');
        }
        if (array_key_exists('scope_ceiling', $input)) {
            PermissionGrantInput::assertScope($input['scope_ceiling']);
        }

        return $input;
    }
}
