<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use Closure;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\{WebhookControlStore, WebhookSecretCipher};
use Ramsey\Uuid\Uuid;

final readonly class WebhookControl
{
    public const array EVENT_TYPES = [
        'comms.message.posted', 'comms.message.deleted', 'comms.entity_discussion.created',
        'comms.entity_discussion.erased', 'comms.omnichannel.message_received', 'comms.message.pinned_to_timeline',
        'soc.post.published', 'soc.post.acknowledged', 'soc.post.mentioned', 'soc.post.ack_reminder_due',
        'soc.post.archived', 'soc.post.erased', 'soc.poll.voted', 'soc.group.created',
        'soc.group.join_requested', 'soc.group.member_joined', 'soc.group.member_left',
        'ntf.notification.created', 'ntf.notification.read', 'ntf.notification.cleared', 'ntf.digest.dispatched',
        'audit.event.recorded', 'audit.merkle_root.sealed', 'audit.export.completed', 'audit.erasure.completed',
    ];

    /** @param Closure(string): string $canonicalize */
    public function __construct(private WebhookControlStore $store, private WebhookSecretCipher $cipher,
        private Closure $canonicalize) {}

    public function execute(ScopeContext $scope, string $command, ?string $id, ?string $key, ?string $etag,
        string $json): array
    {
        if ($key === null || preg_match('/\A[A-Za-z0-9_.:-]{1,96}\z/', $key) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_idempotency_key_required', 'Idempotency-Key header is required.', httpStatusOverride: 400);
        }
        if ($command !== 'create' && ($etag === null || preg_match('/\A"([1-9][0-9]{0,17})"\z/', $etag, $match) !== 1)) {
            throw new DomainProblem(ProblemCategory::PreconditionFailed, 'audit.webhook_if_match_required', 'If-Match header is required.', httpStatusOverride: 428);
        }

        try {
            $canonical = ($this->canonicalize)($json === '' ? '{}' : $json);
            $data = json_decode($canonical, false, 16, JSON_THROW_ON_ERROR);
        } catch (\InvalidArgumentException | \JsonException) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_payload', 'Invalid webhook payload.');
        }
        if (!$data instanceof \stdClass) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_payload', 'Invalid webhook payload.');
        }

        $digest = hash('sha256', $command."\0".$etag."\0".$canonical);
        $id ??= Uuid::uuid7()->toString();
        $values = $this->values($scope, $id, $command, (array) $data);

        return $command === 'create'
            ? $this->store->create($scope, $id, $key, $digest, $values)
            : $this->store->mutate($scope, $command, $id, $key, $digest, $match[1], $values);
    }

    private function values(ScopeContext $scope, string $id, string $command, array $input): array
    {
        $allowed = match ($command) {
            'create' => ['target_url', 'event_types', 'signing_secret', 'active_role_id'],
            'update' => ['target_url', 'event_types', 'is_active', 'active_role_id'],
            'rotate' => ['signing_secret'],
            'delete', 'replay', 'test' => [],
            default => throw new \LogicException('Unknown webhook command.'),
        };
        if (array_diff(array_keys($input), $allowed) !== []
            || ($command === 'create' && array_diff(['target_url', 'event_types', 'signing_secret'], array_keys($input)) !== [])
            || ($command === 'rotate' && !isset($input['signing_secret']))
            || ($command === 'update' && $input === [])) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_payload', 'Invalid webhook command payload.');
        }
        if (array_key_exists('target_url', $input)) {
            $input['target_url'] = WebhookDestination::requirePublicHttps($input['target_url']);
        }
        if (array_key_exists('event_types', $input)) {
            $events = $input['event_types'];
            if (!is_array($events) || !array_is_list($events) || $events === []
                || array_filter($events, static fn (mixed $event): bool => is_string($event)
                    && in_array($event, self::EVENT_TYPES, true)) !== $events
                || array_values(array_unique($events)) !== $events) {
                throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_event_types', 'Invalid webhook event types.');
            }
        }
        if (array_key_exists('is_active', $input) && !is_bool($input['is_active'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_payload', 'Invalid webhook active flag.');
        }
        if (array_key_exists('active_role_id', $input) && $input['active_role_id'] !== null
            && $input['active_role_id'] !== $scope->activeRoleId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'audit.webhook_projection_role_denied', 'Webhook projection role denied.');
        }
        if (array_key_exists('signing_secret', $input)) {
            $secret = is_string($input['signing_secret']) ? base64_decode($input['signing_secret'], true) : false;
            if ($secret === false || strlen($secret) !== 32) {
                throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_secret', 'Webhook signing secret must be 32 raw bytes.');
            }
            $input['signing_secret_encrypted'] = bin2hex($this->cipher->encrypt($secret, $scope->accountId,
                (string) $scope->scopeId, $id));
            unset($input['signing_secret']);
        }

        return $input;
    }
}
