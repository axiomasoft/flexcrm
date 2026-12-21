<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Marketing;

use FlexCrm\Modules\Sales\Application\Actions\DispatchCampaignAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignDeliveryOutcomeAction;
use FlexCrm\Modules\Sales\Application\Actions\SaveCampaignAction;
use FlexCrm\Modules\Sales\Application\Queries\ListCampaignDeliveriesQuery;
use FlexCrm\Modules\Sales\Application\Queries\ListCampaignsQuery;
use FlexCrm\Modules\Sales\Application\Queries\ReadCampaignQuery;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\ServiceProvider;

final class CampaignDeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CampaignTransportSimulator::class);
        $this->app->scoped(DispatchCampaignRepository::class);
        $this->app->scoped(CampaignDeliveryWorker::class);
        $this->app->scoped(CampaignScheduler::class);
        $this->app->scoped(SaveCampaignAction::class);
        $this->app->scoped(ListCampaignsQuery::class);
        $this->app->scoped(ReadCampaignQuery::class);
        $this->app->scoped(ListCampaignDeliveriesQuery::class);
        $this->app->scoped(DispatchCampaignAction::class);
        $this->app->scoped(RecordCampaignDeliveryOutcomeAction::class);
    }
}
