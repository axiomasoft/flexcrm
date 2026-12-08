<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use Illuminate\Container\Container;
use Override;

final class AnalysisContainer extends Container
{
    /** @param array<mixed> $parameters */
    #[Override]
    public function make($abstract, array $parameters = []): mixed
    {
        $resolved = Container::getInstance()->make($abstract, $parameters);

        // Native anonymous class names contain a NUL byte. Larastan uses the
        // declared class-string type when the container probe returns null.
        if (is_object($resolved) && str_contains($resolved::class, "\0")) {
            return null;
        }

        return $resolved;
    }
}
