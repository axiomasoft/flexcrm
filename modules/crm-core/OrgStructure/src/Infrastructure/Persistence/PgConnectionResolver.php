<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Persistence;

use Closure;
use Illuminate\Database\ConnectionInterface;

final readonly class PgConnectionResolver
{
    /** @var Closure(): ConnectionInterface */
    private Closure $resolver;

    /**
     * @param  (callable(): ConnectionInterface)|ConnectionInterface  $source
     */
    public function __construct(callable|ConnectionInterface $source)
    {
        $this->resolver = $source instanceof ConnectionInterface
            ? static fn (): ConnectionInterface => $source
            : Closure::fromCallable($source);
    }

    public function connection(): ConnectionInterface
    {
        return ($this->resolver)();
    }
}
