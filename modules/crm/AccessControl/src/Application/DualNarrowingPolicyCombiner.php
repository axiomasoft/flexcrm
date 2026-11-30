<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;

final class DualNarrowingPolicyCombiner
{
    public function intersect(ResolvedFieldPolicy $policy, ResolvedFieldPolicy ...$constraints): ResolvedFieldPolicy
    {
        $rules = $policy->rules;
        foreach ($constraints as $constraint) {
            foreach ($rules as $field => $rule) {
                $rules[$field] = ResolvedFieldPolicy::intersectRules(
                    $rule,
                    $constraint->rules[$field] ?? ['mode' => FieldPolicyMode::Hidden],
                );
            }
        }

        return ResolvedFieldPolicy::fromRules($rules);
    }
}
