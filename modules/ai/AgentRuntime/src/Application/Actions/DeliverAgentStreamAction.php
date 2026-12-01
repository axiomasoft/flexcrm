<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Application\Services\{PiiMaskingGateway, StreamingPiiDemasker};
use FlexCrm\Modules\AgentRuntime\Contracts\{AgentAccessAuthority, RunContext, RuntimeFailure};
use Generator;

final readonly class DeliverAgentStreamAction
{
    public function __construct(private AgentAccessAuthority $authority, private RunStateStore $runs, private PiiMaskingGateway $pii) {}

    /** @param iterable<string> $chunks
     *  @return Generator<int, string>
     */
    public function execute(RunContext $run, iterable $chunks): Generator
    {
        $demasker = new StreamingPiiDemasker(fn (string $category, string $slot, ?string $case): ?string =>
            $this->pii->resolve($run, $category, $slot, $case));
        foreach ($chunks as $chunk) {
            $this->assertCurrent($run);
            $output = $demasker->push($chunk);
            if ($output !== '') {
                $this->assertCurrent($run);
                yield $output;
            }
        }
        $this->assertCurrent($run);
        yield $demasker->finish();
    }

    private function assertCurrent(RunContext $run): void
    {
        $this->runs->active($run);
        if (!$this->authority->mayDeliver($run)) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }
    }
}
