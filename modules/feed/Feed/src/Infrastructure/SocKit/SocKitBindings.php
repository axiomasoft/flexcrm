<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Illuminate\Support\ServiceProvider;
use SocKit\Audience\AudienceEvaluator;
use SocKit\Groups\GroupsServiceProvider;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\PostsServiceProvider;
use SocKit\Reactions\ReactionsServiceProvider;
use SocKit\SocKitServiceProvider;

final class SocKitBindings extends ServiceProvider
{
    public const string AUDIENCE_RESOLVER = AudienceEvaluator::class;

    public function register(): void
    {
        $this->app->scoped(OwnerTransactionRunner::class, FeedOwnerTransactionRunner::class);
        $this->app->register(SocKitServiceProvider::class);
        $this->app->register(GroupsServiceProvider::class);
        $this->app->register(PostsServiceProvider::class);
        $this->app->register(ReactionsServiceProvider::class);
        $this->app->scoped(MediaResolver::class, SocKitResourceAuthority::class);
        $this->app->scoped(EnsureFeedSurface::class);
        $this->app->singleton(FeedPublicationMissingReceiptPolicy::class);
    }
}
