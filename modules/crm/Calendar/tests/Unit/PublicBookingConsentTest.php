<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Application\Services\PublicBookingHandler;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingRateLimiter;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingStore;
use FlexCrm\Modules\Calendar\Domain\FreeBusySweepLine;
use FlexCrm\Modules\Calendar\Presentation\Http\Controllers\PublicBookingController;
use FlexCrm\Modules\Calendar\Presentation\Http\Routes\CalendarHttpBoundary;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

final class PublicBookingConsentTest extends TestCase
{
    public function testHttpConfirmRequiresSeparateConsentBeforeWriting(): void
    {
        $company = '01947f29-7c00-7000-8000-000000000001';
        $token = str_repeat('a', 64);
        $scope = new ScopeContext('flexcrm', $company, 'fixture', $company, ScopeMode::Scoped, [$company], null, null,
            SchemaSearchPath::from(['office_ops', 'pg_temp']), scopeGucNoun: 'company');
        $db = $this->createStub(Connection::class);
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static fn (callable $work) => $work());
        $database->method('connection')->willReturn($db);
        $database->method('scope')->willReturn($scope);
        $store = $this->createMock(PublicBookingStore::class);
        $store->expects(self::once())->method('resolve')->with($db, $company, $token, true)
            ->willReturn((object) ['pdn_consent_version' => 'v1']);
        $store->expects(self::never())->method('confirm');
        $service = new PublicBookingHandler($database, $this->createStub(PublicBookingRateLimiter::class), $store,
            new FreeBusySweepLine(), new CalendarWakeupScheduler($this->createStub(WakeupScheduler::class)));
        $container = new Container();
        $container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en')));
        Validator::setFacadeApplication($container);
        try {
            $request = Request::create('/api/v1/public/booking/'.$token.'/confirm', 'POST',
                server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '192.0.2.10'],
                content: json_encode(['id' => $company, 'hold_token' => str_repeat('b', 64), 'pdn_consent_version' => 'v1'], JSON_THROW_ON_ERROR));
            $response = (new CalendarHttpBoundary())->handle($request,
                static fn (Request $request) => (new PublicBookingController($service))->confirm($request, $token));
            self::assertSame(422, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            self::assertSame('cal.booking.consent_required', json_decode($response->getContent(), true)['error_code']);
        } finally {
            Validator::clearResolvedInstances();
            Validator::setFacadeApplication(null);
        }
    }
}
