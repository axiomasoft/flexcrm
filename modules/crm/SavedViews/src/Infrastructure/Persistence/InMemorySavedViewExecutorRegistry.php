<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Persistence;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * In-memory registry dispatching SavedView execution to the domain-registered `SavedViewEntityExecutor`.
 */
final class InMemorySavedViewExecutorRegistry implements SavedViewExecutorRegistry
{
    /** @var list<SavedViewEntityExecutor> */
    private array $executors = [];

    /**
     * @param iterable<SavedViewEntityExecutor> $executors
     */
    public function __construct(iterable $executors = [])
    {
        foreach ($executors as $executor) {
            $this->register($executor);
        }
    }

    public function register(SavedViewEntityExecutor $executor): void
    {
        $this->executors[] = $executor;
    }

    public function resolve(EntityTypeKey $entityType): SavedViewEntityExecutor
    {
        foreach ($this->executors as $executor) {
            if ($executor->supports($entityType)) {
                return $executor;
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'views.executor_not_registered',
            detail: sprintf('No SavedViewEntityExecutor is registered for entity type "%s".', $entityType->value),
            context: ['entity_type' => $entityType->value],
        );
    }
}
