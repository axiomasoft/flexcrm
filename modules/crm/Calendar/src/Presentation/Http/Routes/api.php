<?php

declare(strict_types=1);

use FlexCrm\Modules\Calendar\Application\Actions\ManagePersonalReminderAction;
use FlexCrm\Modules\Calendar\Application\Actions\ReadScheduleWindowAction;
use FlexCrm\Modules\Calendar\Application\Queries\ListPersonalRemindersQuery;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\CalendarDirectoryController;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\CalendarEventController;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\CaldavController;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\PublicBookingController;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\ResourceBookingController;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\SyncConnectionController;
use FlexCrm\Modules\Calendar\Presentation\Http\Routes\CalendarHttpBoundary;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', CalendarHttpBoundary::class])->group(static function (): void {
    Route::prefix('api/v1')->group(static function (): void {
        Route::get('calendars', [CalendarDirectoryController::class, 'index']);
        Route::post('calendars', [CalendarDirectoryController::class, 'save']);
        Route::get('calendars/{id}', [CalendarDirectoryController::class, 'show'])->whereUuid('id');
        Route::match(['PUT', 'PATCH'], 'calendars/{id}', [CalendarDirectoryController::class, 'save'])->whereUuid('id');
        Route::delete('calendars/{id}', [CalendarDirectoryController::class, 'delete'])->whereUuid('id');
        Route::put('calendars/{id}/shares', [CalendarDirectoryController::class, 'share'])->whereUuid('id');
        Route::get('calendar/workspace-window', ReadScheduleWindowAction::class);
        Route::get('calendar/free-busy', [CalendarDirectoryController::class, 'freeBusy']);
        Route::post('calendar/booking-types', [CalendarDirectoryController::class, 'bookingType']);
        Route::post('calendar/caldav-password', [CalendarDirectoryController::class, 'password']);

        foreach ([
            'events' => CalendarEventController::class,
            'resources' => ResourceBookingController::class,
            'sync-connections' => SyncConnectionController::class,
        ] as $segment => $controller) {
            $path = 'calendar/'.$segment;
            Route::get($path, [$controller, 'index']);
            Route::post($path, [$controller, 'save']);
            Route::get($path.'/{id}', [$controller, 'show'])->whereUuid('id');
            Route::match(['PUT', 'PATCH'], $path.'/{id}', [$controller, 'save'])->whereUuid('id');
            Route::delete($path.'/{id}', [$controller, 'delete'])->whereUuid('id');
        }
        Route::post('calendar/events/{id}/rsvp', [CalendarEventController::class, 'respond'])->whereUuid('id');
        Route::get('calendar/personal-reminders', ListPersonalRemindersQuery::class);
        Route::post('calendar/personal-reminders', [ManagePersonalReminderAction::class, 'create']);
        Route::patch('calendar/personal-reminders/{id}', [ManagePersonalReminderAction::class, 'update'])->whereUuid('id');
        Route::delete('calendar/personal-reminders/{id}', [ManagePersonalReminderAction::class, 'cancel'])->whereUuid('id');
        Route::post('calendar/bookings', [ResourceBookingController::class, 'book']);
        Route::delete('calendar/bookings/{id}', [ResourceBookingController::class, 'release'])->whereUuid('id');
        Route::post('calendar/sync-connections/{id}/sync', [SyncConnectionController::class, 'sync'])->whereUuid('id');

        Route::get('public/booking/{token}/slots', [PublicBookingController::class, 'slots'])->where('token', '[0-9a-f]{64}');
        Route::post('public/booking/{token}/hold', [PublicBookingController::class, 'hold'])->where('token', '[0-9a-f]{64}');
        Route::post('public/booking/{token}/confirm', [PublicBookingController::class, 'confirm'])->where('token', '[0-9a-f]{64}');
    });

    Route::get('.well-known/caldav', [CaldavController::class, 'discovery']);
    Route::match(['OPTIONS', 'PROPFIND', 'REPORT', 'GET', 'HEAD', 'PUT', 'DELETE', 'PROPPATCH'], 'caldav/{path?}',
        CaldavController::class)->where('path', '.*');
});
