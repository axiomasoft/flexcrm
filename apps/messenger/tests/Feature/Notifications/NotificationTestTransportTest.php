<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use FlexCrm\Modules\Notifications\Infrastructure\IsolatedNotificationTestTransport;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use stdClass;

final class NotificationTestTransportTest extends ServiceComponentTestCase
{
    private const string PATH = '/api/v1/notifications/preferences/test';

    public function testLostAcknowledgementAndStaleSenderAreReconciledByReceiptWithoutSendingAgain(): void
    {
        $db = $this->runtimeConnection();
        $binding = $db->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $actor = UuidV7::generate();
        $company = UuidV7::generate();
        $forRole = static fn (string $role): ScopeContext => new ScopeContext(
            'flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor, $role,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
            ),
        );
        $scope = $forRole(UuidV7::generate());
        $otherRole = $forRole(UuidV7::generate());
        $probe = (object) ['sends' => 0, 'lookups' => 0, 'available' => false];
        $probe->expire = static fn (string $id) => TenantSqlTransaction::run($db, $scope, static fn () =>
            $db->table('notifications.ntf_test_intents')->where('id', $id)
                ->update(['lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() - interval '1 second'")]));
        $transport = $this->app->make(IsolatedNotificationTestTransport::class);
        $fault = new readonly class($transport, $probe) extends IsolatedNotificationTestTransport {
            public function __construct(private IsolatedNotificationTestTransport $inner, private stdClass $probe) {}

            public function deliver(ScopeContext $scope, string $channel, string $id): bool
            {
                ++$this->probe->sends;
                $accepted = $this->inner->deliver($scope, $channel, $id);
                if ($this->probe->sends === 1) {
                    throw new RuntimeException('Lost reply after receipt.');
                }
                ($this->probe->expire)($id);

                return $accepted;
            }

            public function acknowledged(ScopeContext $scope, string $channel, string $id): bool
            {
                ++$this->probe->lookups;

                return $this->probe->available && $this->inner->acknowledged($scope, $channel, $id);
            }
        };
        $this->app->instance(IsolatedNotificationTestTransport::class, $fault);
        $payload = ['category' => 'tasks', 'channel' => 'in_app', 'fixtureId' => 'test-notice'];
        $key = UuidV7::generate();
        $this->requestAs($scope, self::PATH, $payload + ['message' => 'Not synthetic'], $key)
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_notification_input');
        self::assertSame(0, $probe->sends);
        $first = $this->requestAs($scope, self::PATH, $payload, $key)->assertStatus(202)->assertJsonPath('state', 'queued');
        $id = $first->json('operationId');
        $url = self::PATH.'s/'.$id;
        $this->requestAs($scope, $url)->assertOk()->assertJsonPath('state', 'uncertain');
        $this->requestAs($otherRole, $url)->assertNotFound()->assertJsonPath('code', 'notification_not_found');
        $this->requestAs($otherRole, self::PATH, $payload, $key)->assertConflict();
        $probe->available = true;
        $this->requestAs($scope, self::PATH, $payload, $key)->assertStatus(202)->assertJsonPath('operationId', $id);
        $this->requestAs($scope, $url)->assertOk()->assertJsonPath('state', 'delivered');
        self::assertSame(1, $probe->sends);
        self::assertSame(2, $probe->lookups);

        $next = $this->requestAs($scope, self::PATH, $payload, UuidV7::generate())->assertStatus(202)->json('operationId');
        self::assertNotSame($id, $next);
        self::assertSame('queued', TenantSqlTransaction::run($db, $scope, static fn () => $db->table('notifications.ntf_test_intents')
            ->useWritePdo()->where('id', $next)->value('state')));
        $this->requestAs($scope, self::PATH.'s/'.$next)->assertOk()->assertJsonPath('state', 'delivered');
        self::assertSame(2, $probe->sends);
        self::assertSame(3, $probe->lookups);
    }

    private function requestAs(ScopeContext $scope, string $path, ?array $payload = null, ?string $key = null): TestResponse
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($key !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $request = Request::create($path, $payload === null ? 'GET' : 'POST', server: $server,
            content: $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR));
        // Tenant selection runs before the API group. Supply the verified session at the kernel boundary.
        $request->attributes->set(MessengerAccess::class, new MessengerAccess($scope, false, ['notifications.preferences.manage']));
        $request->attributes->set(RealtimePrincipal::class, new RealtimePrincipal($scope, hash('sha256', $scope->actorId)));
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response);
    }
}
