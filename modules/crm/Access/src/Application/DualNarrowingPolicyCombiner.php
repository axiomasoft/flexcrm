<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application;

use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;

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
