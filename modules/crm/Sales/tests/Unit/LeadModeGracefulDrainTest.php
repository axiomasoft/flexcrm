<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Lead\Actions\SetLeadModeAction;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Stage\Actions\CreateSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesStateMachine;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Domain\Stage\StageTransitionRules;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmHttpBoundary;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class LeadModeGracefulDrainTest extends TestCase
{
    public function testDisabledLeadCreationReturnsRfc9457Conflict(): void
    {
        $mode = $this->createStub(LeadModeRepository::class);
        $mode->method('enabled')->willReturn(false);
        $records = $this->createMock(SalesRecordRepository::class);
        $records->expects($this->never())->method('insert');
        $events = $this->createStub(SalesEventPublisher::class);
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static fn (callable $work): mixed => $work());
        $action = new CreateSalesRecordAction(
            $this->access(), $this->createStub(FieldPolicyEnforcerPort::class), $mode,
            $this->createStub(LocalEntityCapPort::class), $this->createStub(ConversionRepository::class),
            $this->createStub(IdempotencyRepository::class),
            new StageTransitioner($records, $this->createStub(SalesStateMachine::class), new StageTransitionRules(), $events), $database, $records,
        );
        $response = (new CrmHttpBoundary())->handle(Request::create('/api/v1/crm/leads', 'POST'),
            fn () => $action->execute(SalesEntity::Lead, ['title' => 'Lead'], 'key', 'hash'));
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('lead_mode_disabled', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
    }

    public function testGracefulDrainDoesNotEnqueueConversionUnlessSelected(): void
    {
        $mode = $this->createStub(LeadModeRepository::class);
        $mode->method('countOpenLeads')->willReturn(52);
        $events = $this->createMock(SalesEventPublisher::class);
        $events->expects($this->once())->method('publish')
            ->with('crm.lead_mode.batch_convert_requested', 'lead_mode', $this->matchesRegularExpression('/^[0-9a-f-]{36}$/'), 1,
                ['batch_size' => 50, 'open_legacy_leads_count' => 52]);
        $action = new SetLeadModeAction($this->access(), $mode, $events,
            new SalesCommandReplay($this->createStub(ConversionRepository::class), $this->createStub(IdempotencyRepository::class)));
        self::assertSame(['enabled' => false, 'open_legacy_leads_count' => 52], $action->execute('graceful_drain'));
        self::assertSame(['enabled' => false, 'open_legacy_leads_count' => 52], $action->execute('batch_convert_to_deals'));
    }

    private function access(): AccessPipelinePort
    {
        $access = $this->createStub(AccessPipelinePort::class);
        $authorization = new PreparedAuthorization(
            new \stdClass(), 'account', 'company', 'actor', 'human', 'actor', 'role', 'owner',
            'session', 'assignment', 1, 1, 1, 1, 1, 1, 'crm.lead.create', ResolvedFieldPolicy::fromRules([]),
        );
        $access->method('prepare')->willReturn($authorization);
        $access->method('execute')->willReturnCallback(static fn (PreparedAuthorization $auth, callable $work): mixed => $work());

        return $access;
    }
}
