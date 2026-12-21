<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use Illuminate\Routing\Router;

final class FeedRoutes
{
    public static function register(Router $router): void
    {
        $router->group(['prefix' => 'api/v1', 'middleware' => ['api']], static function (Router $router): void {
            $router->get('feed/posts', [FeedController::class, 'index'])->name('feed.posts.index');
            $router->post('feed/posts', [FeedController::class, 'store'])->name('feed.posts.store');
            $router->post('feed/posts/preview-audience', [FeedController::class, 'previewAudience'])->name('feed.posts.preview_audience');
            $router->get('feed/posts/publish-status/{operation}', [FeedController::class, 'publishStatus'])->whereUuid('operation')->name('feed.posts.publish_status');
            $router->post('feed/posts/subjects/resolve', [FeedController::class, 'resolveSubjects'])->name('feed.posts.subjects.resolve');
            $router->post('feed/posts/{post}/ack', [FeedController::class, 'acknowledge'])->whereUuid('post')->name('feed.posts.ack');
            $router->get('feed/posts/{post}/ack-report', [FeedController::class, 'ackReport'])->whereUuid('post')->name('feed.posts.ack_report');
            $router->get('feed/posts/{post}/outcome', [FeedController::class, 'outcome'])->whereUuid('post')->name('feed.posts.outcome');
            $router->post('feed/posts/{post}/reminders/reconcile', [FeedController::class, 'reconcileReminders'])->whereUuid('post');
            $router->get('feed/activity-stream', [FeedController::class, 'activity'])->name('feed.activity');
            $router->post('groups', [FeedController::class, 'createGroup'])->name('feed.groups.store');
            $router->post('polls', [PollController::class, 'store'])->name('feed.polls.store');
            $router->post('polls/{poll}/vote', [PollController::class, 'vote'])->whereUuid('poll')->name('feed.polls.vote');
            $router->post('polls/{poll}/close', [PollController::class, 'close'])->whereUuid('poll')->name('feed.polls.close');
            $router->get('polls/{poll}/results', [PollController::class, 'results'])->whereUuid('poll')->name('feed.polls.results');
        });
    }
}
