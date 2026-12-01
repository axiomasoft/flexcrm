<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\ChatomFeed;

use Chatom\Documents\Data\MessageDocument;
use FlexCrm\Modules\Feed\Application\Ports\FeedPublication;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStorePort;
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedPost;

final readonly class ChatomFeedStore implements CompanyFeedStorePort
{
    public function __construct(private FeedPublication $publication) {}

    public function driver(): string
    {
        return 'chatom_feed';
    }

    public function publish(FeedContext $access, FeedPost $post): string
    {
        $document = $post->body === null ? null : MessageDocument::fromPlainText($post->body)->toArray();
        $this->publication->add($access, $post, $this->driver(), $post->id, $document);

        return $post->id;
    }

    public function readMany(FeedContext $access, array $postIds): array
    {
        return $this->publication->readMany($postIds);
    }
}
