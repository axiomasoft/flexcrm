<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Template;

final class SafePlaceholderInterpolator
{
    /** @param array<string,string> $values Trusted, flat placeholder names and values. */
    public function interpolate(string $template, array $values): string
    {
        $placeholders = [];
        foreach ($values as $key => $value) {
            $placeholders['{{'.$key.'}}'] = $value;
        }

        return strtr($template, $placeholders);
    }
}
