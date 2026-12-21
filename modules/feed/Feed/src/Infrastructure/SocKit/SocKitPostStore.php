<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\FeedPublication;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStore;
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\ValueObjects\FeedRichDocument;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\GroupRef;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Posts;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

/**
 * Native SocKit post store executing Tx1 outside any outer database transaction.
 */
final readonly class SocKitPostStore implements CompanyFeedStore
{
    public function __construct(
        private Posts $posts,
        private OperationHandles $handles,
        private DatabaseManager $database,
        private FeedPublication $publication,
    ) {}

    public function driver(): string
    {
        return 'sockit';
    }

    public function publish(FeedContext $access, FeedPost $post): string
    {
        if ($this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new LogicException('SocKitPostStore::publish() must be called outside any open database transaction.');
        }

        $surface = $this->surfaceRef($access, $post);
        $handle = $this->handles->forSurface($surface);
        $audience = $surface->host->type === 'group'
            ? AudienceSpec::group(new GroupRef($post->target))
            : AudienceSpec::contour($surface->host->type, $surface->host);
        $richBody = FeedRichDocument::fromPlainText($post->body ?? $post->title);
        $command = new PostCommand(
            surface: $surface,
            body: $richBody->plainText,
            audience: $audience,
            publish: true,
            format: 'plain',
        );
        $envelope = new CommandEnvelope(
            key: new CommandKey($post->id),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'feed.posts', 'posts.create'),
            digest: $this->posts->digest($handle, $command),
        );

        $result = $this->posts->create($handle, $command, $envelope);

        return $this->extractPublishedPostId($result);
    }

    public function lookup(FeedContext $access, FeedPost $post): ?string
    {
        if ($this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new LogicException('SocKitPostStore::lookup() must be called outside any open database transaction.');
        }

        $surface = $this->surfaceRef($access, $post);
        $handle = $this->handles->forSurface($surface);
        $namespace = new CommandNamespace($handle->actor->installation, $surface->panel, 'feed.posts', 'posts.create');
        $result = $this->posts->lookup($handle, $namespace, new CommandKey($post->id));
        if ($result === null) {
            return null;
        }

        return $this->extractPublishedPostId($result);
    }

    private function extractPublishedPostId(\SocKit\Posts\Data\PostResult $result): string
    {
        $resource = $result->operation->resource;
        $revision = $result->operation->revision;
        if (!$result->operation->isSuccess()
            || !$result->isPublished()
            || $resource === null
            || $resource->kind !== 'post'
            || $resource->panel->value !== FeedPanelProvider::ID
            || $revision === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.sockit_publish_failed', 'SocKit publication did not return a confirmed published revision.');
        }

        return $resource->id;
    }

    public function readMany(FeedContext $access, array $postIds): array
    {
        return $this->publication->readMany($postIds);
    }

    private function surfaceRef(FeedContext $access, FeedPost $post): SurfaceRef
    {
        return match ($post->surface) {
            'company.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId($post->requiresAck ? 'flexcrm.announcements' : 'flexcrm.company-feed'),
                new HostEntityRef('company', $post->target),
                new Incarnation(1),
            ),
            'dept.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.department-feed'),
                new HostEntityRef('department', $post->target),
                new Incarnation(1),
            ),
            'group.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.group-feed'),
                new HostEntityRef('group', $access->companyId().':'.$post->target),
                new Incarnation(1),
            ),
            'holding.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.holding-feed'),
                new HostEntityRef('holding', $post->target),
                new Incarnation(1),
            ),
            default => throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_surface', 'Invalid feed surface.'),
        };
    }
}
