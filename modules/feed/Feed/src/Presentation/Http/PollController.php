<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Feed\Application\Actions\ClosePollAction;
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final readonly class PollController
{
    public function __construct(private FeedPrincipal $principal, private PollService $polls) {}

    #[RequiresPermission('soc.post.create')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function store(Request $request): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(self::rules());
        $poll = self::definition($data);
        $post = new FeedPost(Uuid::uuid7()->toString(), 'poll', $poll->question, null, 'company.feed',
            $access->scope->scopeId, null, false);

        return new JsonResponse(['poll_id' => $this->polls->create($access, $post, $poll), 'post_id' => $post->id], 201);
    }

    #[RequiresPermission('soc.poll.vote')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function vote(string $poll, Request $request): Response
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(['option_ids' => 'required|array|list|min:1|max:50', 'option_ids.*' => 'required|uuid|distinct']);
        $this->polls->vote($access, $poll, $data['option_ids']);

        return new Response('', 204);
    }

    public function results(string $poll, Request $request): JsonResponse
    {
        return new JsonResponse($this->polls->results($this->principal->resolve($request), $poll), headers: ['Cache-Control' => 'no-store']);
    }

    #[RequiresPermission('soc.post.create')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function close(string $poll, Request $request, ClosePollAction $close): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $expectedState = (string) ($request->input('expectedState') ?? $request->input('expected_state') ?? 'open');
        $idempotencyKey = $request->header('Idempotency-Key');

        return new JsonResponse($close->handle(
            $access,
            $poll,
            $expectedState,
            is_string($idempotencyKey) && trim($idempotencyKey) !== '' ? $idempotencyKey : null,
        ), headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string,string> */
    public static function rules(): array
    {
        return [
            'question' => 'required|string|max:1024', 'options' => 'required|array|list|min:2|max:50',
            'options.*' => 'required|string|max:512', 'is_anonymous' => 'required|boolean',
            'allow_multiple' => 'boolean', 'allow_vote_change' => 'boolean',
            'k_anonymity_min' => 'integer|min:5|max:32767', 'closes_at' => 'required|date|after:now',
        ];
    }

    /** @param array<string,mixed> $data */
    public static function definition(array $data): PollDefinition
    {
        return new PollDefinition(
            Uuid::uuid7()->toString(), $data['question'], $data['options'], (bool) $data['is_anonymous'],
            (bool) ($data['allow_multiple'] ?? false), (bool) ($data['allow_vote_change'] ?? false),
            (int) ($data['k_anonymity_min'] ?? 5), new DateTimeImmutable($data['closes_at']),
        );
    }
}
