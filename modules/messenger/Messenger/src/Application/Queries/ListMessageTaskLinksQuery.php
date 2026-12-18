<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Messenger\Application\Actions\ReadMessageReferenceAction;
use FlexCrm\Modules\Messenger\Application\Dtos\ReadMessageReferenceInput;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Media\MessengerWireClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class ListMessageTaskLinksQuery
{
    public function __construct(private ReadMessageReferenceAction $messages, private MessengerWireClient $tasks) {}

    public function channel(Request $request, string $channel, string $message): JsonResponse
    {
        return $this->links($request, $message, $channel);
    }

    public function discussion(Request $request, string $entityType, string $entityId, string $message): JsonResponse
    {
        return $this->links($request, $message, null, new EntityReference($entityType === 'tenant_company' ? 'company' : $entityType, $entityId),
            $entityType === 'tenant_company');
    }

    private function links(Request $request, string $message, ?string $channel, ?EntityReference $entity = null, bool $company = false): JsonResponse
    {
        $access = $request->attributes->get(MessengerAccess::class);
        $cursor = $request->validate(['cursor' => 'sometimes|string|max:2048'])['cursor'] ?? null;
        if (!$access instanceof MessengerAccess || ($entity && $company !== ($entity->type === 'company' && $entity->id === $access->companyId))) {
            throw ReadMessageReferenceAction::missing();
        }
        try {
            $input = $entity ? $this->messages->forSubject($access, $entity, $message)
                : new ReadMessageReferenceInput('messenger', $channel, $message);
            $proof = $this->messages->execute($access, $input);
            if ($entity && ($proof['subject'] !== ['type' => $company ? 'tenant_company' : $entity->type, 'id' => $entity->id]
                || $request->header('X-Discussion-Channel', $input->channelId) !== $input->channelId)) {
                throw ReadMessageReferenceAction::missing();
            }
            $result = $this->tasks->call($access, 'crm',
                new WireOperation('tasks.messages.task_links', 'POST', '/internal/v1/tasks/message-links', mutation: false),
                UuidV7::generate(), null, ['source' => $input->source(), 'accessEpoch' => $proof['accessEpoch'], 'cursor' => $cursor]);
            if ($this->messages->execute($access, $input) !== $proof) {
                throw ReadMessageReferenceAction::missing();
            }
        } catch (DomainProblem $error) {
            throw in_array($error->httpStatus(), [403, 404, 409], true) ? ReadMessageReferenceAction::missing() : $error;
        }

        $items = $result->data->data ?? null;
        $next = $result->data->next_cursor ?? null;
        if ($result->status !== 200 || $result->outcome !== WireOutcome::Applied || $result->replayed
            || !is_array($items) || !array_is_list($items) || count($items) > 10
            || ($next !== null && (!is_string($next) || strlen($next) > 2048))) {
            throw self::unavailable();
        }
        $links = [];
        foreach ($items as $item) {
            if (!EntityReference::isUuid($item->taskId ?? null)) {
                throw self::unavailable();
            }
            $links[] = ['taskId' => $item->taskId];
        }

        return new JsonResponse(['data' => $links, 'next_cursor' => $next], headers: ['Cache-Control' => 'no-store']);
    }

    private static function unavailable(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'messenger.task_links_unavailable', 'Task links unavailable.');
    }
}
