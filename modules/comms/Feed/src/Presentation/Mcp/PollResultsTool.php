<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Mcp;

use FlexChassis\Kernel\Ports\McpToolPort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\PollToolDescriptor;
use Ramsey\Uuid\Uuid;

final readonly class PollResultsTool implements McpToolPort
{
    public function __construct(private PollService $polls) {}

    public function toolName(): string
    {
        return 'soc.get_poll_results';
    }

    public function descriptor(): array
    {
        return PollToolDescriptor::build($this->toolName(), 'Read poll results visible to the requesting actor.', true, [],
            ['poll_id' => ['type' => 'string', 'format' => 'uuid']], ['poll_id'], [
                'results_suppressed' => ['type' => 'boolean'], 'vote_count' => ['type' => ['integer', 'null']],
                'options' => ['type' => ['array', 'null'], 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['option_id', 'label', 'votes'],
                    'properties' => ['option_id' => ['type' => 'string', 'format' => 'uuid'],
                        'label' => ['type' => 'string'], 'votes' => ['type' => 'integer']],
                ]],
            ]);
    }

    public function invoke(ScopeContext $scope, array $arguments): array
    {
        $id = $arguments['poll_id'] ?? null;
        if (count($arguments) !== 1 || !is_string($id) || !Uuid::isValid($id)) {
            throw new FeedProblem(422, 'invalid-poll-id');
        }

        return $this->polls->results(new FeedAccess($scope, []), $id);
    }
}
