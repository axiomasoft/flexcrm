<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Console;

use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedPublicationWorker;
use Illuminate\Console\Command;

final class PublishPendingPostsCommand extends Command
{
    protected $signature = 'feed:posts:publish-pending {--limit=50} {--lease=30}';
    protected $description = 'Claim and publish pending or uncertain feed publication intents.';

    public function handle(FeedPublicationWorker $worker, CellProcessScope $processScope): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $lease = max(1, min(120, (int) $this->option('lease')));
        $scope = $processScope->resolve();

        $processed = 0;
        while ($processed < $limit && $worker->processNext($scope, $lease)) {
            $processed++;
        }

        $this->info("Processed {$processed} feed publication intent(s).");

        return self::SUCCESS;
    }
}
