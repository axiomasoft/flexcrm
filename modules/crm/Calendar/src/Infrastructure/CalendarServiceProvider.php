<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use App\Operations\OperationReceiptStore;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Calendar\Application\Actions\ManagePersonalReminderAction;
use FlexCrm\Modules\Calendar\Application\Queries\ListPersonalRemindersQuery;
use FlexCrm\Modules\Calendar\Application\Services\BookResourceHandler;
use FlexCrm\Modules\Calendar\Application\Services\MeetingPairService;
use FlexCrm\Modules\Calendar\Contracts as Port;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories as Repository;
use FlexCrm\Modules\Sales\Contracts\PairedCalendarEvent;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->bindPorts();
        $this->registerRepositories();
        $this->registerWakeupHandlers();
        $this->app->singleton(BookResourceHandler::class);
        $this->bindReceiptStore();
        $this->app->singleton(Repository\ManagePersonalReminderRepository::class);
        $this->app->singleton(ManagePersonalReminderAction::class);
        $this->app->singleton(ListPersonalRemindersQuery::class);
    }

    private function bindPorts(): void
    {
        foreach ([
            Port\MeetingPairSync::class => Repository\PgCalendarEventRepository::class,
            PairedCalendarEvent::class => MeetingPairService::class,
            Port\PublicBookingStore::class => Repository\PgPublicBookingRepository::class,
            Port\PublicBookingRateLimiter::class => Repository\RedisPublicBookingRateLimiter::class,
            Port\CalendarWakeupStore::class => Repository\PgCalendarWakeupRepository::class,
            Port\CaldavPasswordStore::class => Repository\PgCaldavPasswordRepository::class,
            Port\CalDavTransport::class => HttpCalDavTransport::class,
            Port\CaldavCodec::class => CaldavEventCodec::class,
            Port\SyncSecretCipher::class => SodiumSyncSecretCipher::class,
            Port\SyncKeyRing::class => CalendarSyncKeys::class,
            Port\CanonicalCalendarJson::class => JcsCanonicalCalendarJson::class,
            Port\CalendarEventStore::class => Repository\GuardedCalendarEventRepository::class,
            Port\CaldavObjectStore::class => Repository\V2CaldavObjectRepository::class,
            Port\CalendarSyncStore::class => Repository\V2CalendarSyncRepository::class,
            Port\CalendarQuery::class => Repository\V2CalendarRepository::class,
            Port\CalendarDirectoryStore::class => Repository\V2CalendarRepository::class,
            Port\ResourceBooking::class => Repository\V2ResourceBookingRepository::class,
        ] as $port => $repository) {
            $this->app->bind($port, $repository);
        }
    }

    private function registerRepositories(): void
    {
        $this->app->singleton(Repository\PgCalendarRepository::class);
        $this->app->singleton(Repository\PgResourceBookingRepository::class);
        $this->app->singleton(Repository\PgCalendarEventRepository::class);
        $this->app->singleton(Repository\PgCaldavObjectRepository::class);
        $this->app->singleton(Repository\PgCalendarSyncRepository::class);
        $this->app->singleton(Repository\V2CalendarRepository::class);
    }

    private function registerWakeupHandlers(): void
    {
        foreach (CalendarWakeupHandlers::kinds() as $kind) {
            $id = CalendarWakeupHandlers::class.':'.$kind->value;
            $this->app->bind($id, static fn ($app) => $app->makeWith(CalendarWakeupHandlers::class, ['kind' => $kind]));
            $this->app->tag($id, 'crm.tasks.wakeup_handlers');
        }
    }

    private function bindReceiptStore(): void
    {
        if (class_exists(OperationReceiptStore::class) && !$this->app->bound(OperationReceiptStore::class)) {
            $this->app->singleton(OperationReceiptStore::class);
        }
    }

    public function boot(TenantSqlGuard $guard): void
    {
        foreach ([
            'cal_calendars', 'cal_calendar_shares', 'cal_events', 'cal_event_overrides', 'cal_event_instances',
            'cal_attendees', 'cal_reminders', 'cal_resources', 'cal_resource_bookings', 'cal_sync_connections',
            'cal_sync_event_map', 'cal_booking_types', 'cal_calendar_changes', 'cal_sync_outbound_intents',
            'cal_booking_consents', 'cal_booking_holds',
        ] as $table) {
            $guard->register('tenant', 'office_ops', $table, 'company_id');
        }
        foreach ([
            'calendars', 'calendar_shares', 'events', 'event_overrides', 'event_instances',
            'attendees', 'reminders', 'personal_reminders', 'resources', 'resource_bookings',
            'sync_connections', 'sync_event_map', 'booking_types', 'calendar_changes',
            'sync_outbound_intents', 'booking_consents', 'booking_holds',
            'sync_changelog', 'work_calendars', 'work_calendar_exceptions',
        ] as $table) {
            $guard->register('tenant', 'calendar', $table, 'company_id');
        }
        $guard->register('tenant', 'tasks', 'wakeups', 'company_id');
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
    }
}
