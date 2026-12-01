<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Mcp;

use DateTimeImmutable;
use FlexChassis\Kernel\Ports\McpToolPort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Application\Ports\McpPollApproval;
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;
use FlexCrm\Modules\Feed\Infrastructure\PollToolDescriptor;
use Ramsey\Uuid\Uuid;

final readonly class CreatePollTool implements McpToolPort
{
    private const array INPUT = [
        'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024],
        'options' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 512]],
        'is_anonymous' => ['type' => 'boolean'],
        'allow_multiple' => ['type' => 'boolean'],
        'allow_vote_change' => ['type' => 'boolean'],
        'k_anonymity_min' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 32767],
        'closes_at' => ['type' => 'string', 'format' => 'date-time'],
    ];

    public function __construct(private PollService $polls, private ?McpPollApproval $approval = null) {}

    public function toolName(): string
    {
        return 'soc.create_poll';
    }

    public function descriptor(): array
    {
        return PollToolDescriptor::build($this->toolName(), 'Create a company feed poll after confirmation.', false, ['soc.post.create'],
            self::INPUT, ['question', 'options', 'is_anonymous', 'closes_at'],
            ['poll_id' => ['type' => 'string', 'format' => 'uuid'], 'post_id' => ['type' => 'string', 'format' => 'uuid']]);
    }

    public function invoke(ScopeContext $scope, array $arguments): array
    {
        $k = array_key_exists('k_anonymity_min', $arguments) ? $arguments['k_anonymity_min'] : 5;
        if (!is_int($k) || $k < 5 || $k > 32767) {
            throw new FeedProblem(422, 'invalid-poll-anonymity-minimum');
        }
        if (array_diff_key($arguments, self::INPUT) !== []
            || !is_string($arguments['question'] ?? null) || !is_array($arguments['options'] ?? null)
            || !is_bool($arguments['is_anonymous'] ?? null) || !is_string($arguments['closes_at'] ?? null)
            || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $arguments['closes_at'])
            || (array_key_exists('allow_multiple', $arguments) && !is_bool($arguments['allow_multiple']))
            || (array_key_exists('allow_vote_change', $arguments) && !is_bool($arguments['allow_vote_change']))) {
            throw new FeedProblem(422, 'invalid-poll');
        }
        $closes = new DateTimeImmutable($arguments['closes_at']);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new FeedProblem(422, 'invalid-poll');
        }
        $definition = new PollDefinition(Uuid::uuid7()->toString(), $arguments['question'], $arguments['options'],
            $arguments['is_anonymous'], $arguments['allow_multiple'] ?? false, $arguments['allow_vote_change'] ?? false, $k, $closes);
        $access = $this->approval?->consume($scope, $this->toolName(), $arguments);
        if ($access === null || $access->scope !== $scope) {
            throw new FeedProblem(403, 'feed-confirmation-required');
        }
        $post = new FeedPost(Uuid::uuid7()->toString(), 'poll', $definition->question, null, 'company.feed', $scope->scopeId, null, false);

        return ['poll_id' => $this->polls->create($access, $post, $definition), 'post_id' => $post->id];
    }
}
