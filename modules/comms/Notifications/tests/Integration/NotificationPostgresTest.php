<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

#[Group('postgres')]
final class NotificationPostgresTest extends ServiceComponentTestCase
{
    public function testMandatoryFanoutSurvivesReplayAndRuntimeRlsKeepsRecipientsSeparate(): void
    {
        $db = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $a = $this->scope(Uuid::uuid7()->toString());
        $b = $this->scope(Uuid::uuid7()->toString());
        $event = Uuid::uuid7()->toString();
        $repo = $this->app->make(Notifications::class);

        $repo->savePreference($a, 'approval', 'daily', ['timezone' => 'UTC', 'start_minute' => 0, 'end_minute' => 1439]);
        $items = array_map(static fn (ScopeContext $scope): object => (object) [
            'source_event_id' => $event, 'recipient_id' => $scope->actorId, 'category' => 'approval',
            'is_mandatory_immediate' => true, 'coalescing_key' => 'suppress',
        ], [$a, $b]);
        $dispatch = $this->app->make(DispatchNotificationBatchHandler::class);
        $stage = fn (): int => $dispatch->handle($a->scopeId, $items);
        self::assertSame(2, TenantSqlTransaction::run($db, $a, $stage));
        self::assertSame(0, TenantSqlTransaction::run($db, $a, $stage));

        $aRow = $repo->inbox($a, null, true)['items'][0];
        $bRow = $repo->inbox($b, null, true)['items'][0];
        self::assertNotSame($aRow->id, $bRow->id);
        self::assertSame('mandatory_immediate', $aRow->urgency);
        self::assertTrue($aRow->is_mandatory_immediate);
        self::assertSame(0, $repo->markRead($a, $bRow->id));
        self::assertSame(1, $repo->markRead($a, $aRow->id));
        self::assertSame([], $repo->inbox($a, null, true)['items']);

        $hidden = TenantSqlTransaction::readOnly($db, $a,
            fn () => $db->table('audit.ntf_notifications')->where('id', $bRow->id)->exists());
        self::assertFalse($hidden);
    }

    private function scope(string $actor): ScopeContext
    {
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $account = '00000000-0000-7000-8000-000000000001';
        $company = '00000000-0000-7000-8000-000000000004';
        $role = '00000000-0000-7000-8000-000000000006';

        return new ScopeContext('flexcrm', $account, $binding->incarnation, $company, ScopeMode::Scoped, [$company],
            $actor, $role, SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation, $binding->protocol, $binding->owner_id,
            ));
    }
}
