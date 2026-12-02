<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Queue;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\MentionFanOutJob;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use InvalidArgumentException;

final readonly class QueuedMentionFanOut implements MentionFanOutQueue
{
    public const string TYPE = 'comms.entity_discussion.mentions';

    public function __construct(private QueueRegistry $queue) {}

    public function dispatch(MessengerAccess $author, EntityReference $entity, int $version, array $message): void
    {
        preg_match_all('/(?<![\w@])@([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})(?![\w-])/u', $message['body'], $matches);
        $recipients = array_slice(array_values(array_diff(array_unique($matches[1]), [$author->actorId])), 0, 20);
        if ($recipients === []) {
            return;
        }
        $binding = $author->scope->binding ?? throw new InvalidArgumentException('Missing trusted tenant binding.');
        $this->queue->dispatch(self::TYPE, [
            'account' => $author->scope->accountId, 'incarnation' => $author->scope->incarnation,
            'company' => $author->companyId, 'actor' => $author->actorId, 'role' => $author->scope->activeRoleId,
            'resource' => $binding->resourceRef, 'generation' => $binding->recoveryGeneration,
            'protocol' => $binding->protocol, 'owner' => $binding->ownerId,
            'type' => $entity->type, 'entity' => $entity->id, 'acl_version' => $version, 'message' => $message['id'],
            'recipients' => implode(',', $recipients),
        ], 'comms:comms-messages');
    }

    /** @param array<string, bool|int|string|null> $payload */
    public static function run(array $payload, MentionFanOutJob $job): void
    {
        $scope = new ScopeContext(
            'flexcrm', $payload['account'], $payload['incarnation'], $payload['company'], ScopeMode::Scoped, [$payload['company']],
            $payload['actor'], $payload['role'], SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $payload['resource'], $payload['incarnation'], $payload['generation'], $payload['protocol'], $payload['owner'],
            ),
        );
        $recipients = explode(',', $payload['recipients']);
        if (count($recipients) > 20 || array_filter($recipients, EntityReference::isUuid(...)) !== $recipients
            || !EntityReference::isUuid($payload['message']) || !is_int($payload['acl_version']) || $payload['acl_version'] < 1) {
            throw new InvalidArgumentException('Invalid mention job payload.');
        }
        $job->handle(new MessengerAccess($scope, false, []), new EntityReference($payload['type'], $payload['entity']),
            $payload['acl_version'], $payload['message'], $recipients);
    }
}
