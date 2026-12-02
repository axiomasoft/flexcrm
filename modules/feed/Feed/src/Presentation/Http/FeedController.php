<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Actions\AcknowledgeAnnouncementAction;
use FlexCrm\Modules\Feed\Application\Actions\CreateFeedGroupAction;
use FlexCrm\Modules\Feed\Application\Actions\PublishFeedPostAction;
use FlexCrm\Modules\Feed\Application\Actions\ReadAckReportAction;
use FlexCrm\Modules\Feed\Application\Actions\ReadActivityStreamAction;
use FlexCrm\Modules\Feed\Application\Actions\ReadFeedAction;
use FlexCrm\Modules\Feed\Application\Services\AnnouncementReminders;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;

final readonly class FeedController
{
    public function __construct(private FeedPrincipal $principal) {}

    public function index(Request $request, ReadFeedAction $read): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(['q' => 'sometimes|required|string|max:500', 'cursor' => 'nullable|string|max:150',
            'limit' => 'integer|min:1|max:100']);

        return new JsonResponse($read->handle($access, $data['q'] ?? null, $data['cursor'] ?? null, (int) ($data['limit'] ?? 20)));
    }

    #[RequiresPermission('soc.post.publish_company')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function store(Request $request, PublishFeedPostAction $publish): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate([
            'kind' => 'required|in:post,announcement', 'title' => 'required|string|max:1024',
            'body' => 'nullable|string|max:65536', 'attachments' => 'sometimes|array', 'requires_ack' => 'boolean',
            'applicable_to_new_hires' => 'boolean', 'ack_deadline_at' => 'nullable|date',
            'pinned_until' => 'nullable|date', 'surface' => 'sometimes|in:company.feed,group.feed,dept.feed,holding.feed',
            'target_id' => 'nullable|uuid', 'department_path' => 'nullable|string|max:1024',
        ]);
        $surface = $data['surface'] ?? 'company.feed';
        if (in_array($surface, ['dept.feed', 'group.feed'], true) && !isset($data['target_id'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.target_required', 'Feed target_id is required for department and group surfaces.');
        }
        $target = $data['target_id'] ?? ($surface === 'holding.feed' ? $access->scope->accountId : $access->scope->scopeId);
        $post = new FeedPost(
            Uuid::uuid7()->toString(), $data['kind'], $data['title'], $data['body'] ?? null,
            $surface, $target,
            $data['department_path'] ?? null, (bool) ($data['requires_ack'] ?? false), (bool) ($data['applicable_to_new_hires'] ?? false),
            isset($data['ack_deadline_at']) ? new DateTimeImmutable($data['ack_deadline_at']) : null,
            isset($data['pinned_until']) ? new DateTimeImmutable($data['pinned_until']) : null,
        );

        return new JsonResponse($publish->handle($access, $post, $data['attachments'] ?? []), 201);
    }

    #[RequiresPermission('soc.post.acknowledge')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function acknowledge(string $post, Request $request, AcknowledgeAnnouncementAction $ack): JsonResponse
    {
        return new JsonResponse($ack->handle($this->principal->resolve($request), $post));
    }

    public function ackReport(string $post, Request $request, ReadAckReportAction $report): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(['cursor' => 'nullable|uuid', 'limit' => 'integer|min:1|max:100']);

        return new JsonResponse($report->handle($access, $post, $data['cursor'] ?? null, (int) ($data['limit'] ?? 20)));
    }

    #[RequiresPermission('soc.post.publish_company')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function reconcileReminders(string $post, Request $request, AnnouncementReminders $reminders): JsonResponse
    {
        $complete = $reminders->dispatch($this->principal->resolve($request), $post);

        return new JsonResponse(['reminders_scheduled' => $complete], $complete ? 200 : 202);
    }

    public function activity(Request $request, ReadActivityStreamAction $read): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(['cursor' => 'nullable|string|max:150', 'limit' => 'integer|min:1|max:100']);

        return new JsonResponse($read->handle($access, $data['cursor'] ?? null, (int) ($data['limit'] ?? 20)));
    }

    #[RequiresPermission('soc.group.create')]
    #[RequiresEntitlement('soc.feed.enabled')]
    public function createGroup(Request $request, CreateFeedGroupAction $groups): JsonResponse
    {
        $access = $this->principal->resolve($request);
        $data = $request->validate(['name' => 'required|string|max:512']);

        return new JsonResponse(['group_id' => $groups->handle($access, $data['name'])], 201);
    }
}
