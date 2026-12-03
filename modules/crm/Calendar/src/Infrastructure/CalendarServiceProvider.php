<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Calendar\Contracts as Port;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories as Repository;
use FlexCrm\Modules\Calendar\Application\Services\MeetingPairService;
use FlexCrm\Modules\Sales\Contracts\PairedCalendarEventPort;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            Port\CalendarQueryPort::class => Repository\PgCalendarRepository::class,
            Port\CalendarDirectoryStore::class => Repository\PgCalendarRepository::class,
            Port\CalendarEventStore::class => Repository\PgCalendarEventRepository::class,
            Port\MeetingPairPort::class => Repository\PgCalendarEventRepository::class,
            PairedCalendarEventPort::class => MeetingPairService::class,
            Port\ResourceBookingPort::class => Repository\PgResourceBookingRepository::class,
            Port\PublicBookingStore::class => Repository\PgPublicBookingRepository::class,
            Port\PublicBookingRateLimiter::class => Repository\RedisPublicBookingRateLimiter::class,
            Port\CalendarSyncStore::class => Repository\PgCalendarSyncRepository::class,
            Port\CalendarWakeupStore::class => Repository\PgCalendarWakeupRepository::class,
            Port\CaldavObjectStore::class => Repository\PgCaldavObjectRepository::class,
            Port\CaldavPasswordStore::class => Repository\PgCaldavPasswordRepository::class,
            Port\CalDavTransport::class => HttpCalDavTransport::class,
            Port\CaldavCodec::class => CaldavEventCodec::class,
            Port\SyncSecretCipher::class => SodiumSyncSecretCipher::class,
            Port\SyncKeyRing::class => CalendarSyncKeys::class,
            Port\CanonicalCalendarJson::class => JcsCanonicalCalendarJson::class,
        ] as $port => $repository) {
            $this->app->bind($port, $repository);
        }
        foreach (CalendarWakeupHandlers::kinds() as $kind) {
            $id = CalendarWakeupHandlers::class.':'.$kind->value;
            $this->app->bind($id, static fn ($app) => $app->makeWith(CalendarWakeupHandlers::class, ['kind' => $kind]));
            $this->app->tag($id, 'crm.tasks.wakeup_handlers');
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
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
    }
}
