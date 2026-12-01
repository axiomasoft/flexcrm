<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Bridge\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewBridgeEvents;
use Illuminate\Contracts\Config\Repository;
use LogicException;

final readonly class PublishReviewBridge
{
    public const string COMMENT_CREATED = 'vaulter.node.comment_created';
    public const string SUGGESTION_DECIDED = 'vaulter.node.suggestion_decided';

    public function __construct(private ReviewBridgeEvents $events, private Repository $config) {}

    /** @return array{actor: string, role: string, trace: string} */
    public function origin(ScopeContext $scope): array
    {
        return [
            'actor' => $scope->actorId ?? throw new LogicException('Review requires an actor.'),
            'role' => $scope->activeRoleId ?? throw new LogicException('Review requires an active role.'),
            'trace' => '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
        ];
    }

    /** @param array{actor: string, role: string, trace: string} $origin */
    public function execute(ScopeContext $scope, array $origin, string $event, string $node, string $anchor, string $excerpt, int $version): void
    {
        $key = $this->config->get('app.key');
        if (!is_string($key) || $key === '') {
            throw new LogicException('Review bridge requires an application key.');
        }

        $digest = hash_hmac('sha256', "files.review\0".$anchor."\0".$excerpt, $key);
        $this->events->publish($scope, $origin, $event, $node, $anchor, $digest, $version);
    }
}
