<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Organization\Infrastructure\Outbox\InitialFilesDirectoryPublisher;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class InitialFilesDirectoryTest extends CanonicalTaskHttpTestCase
{
    public function test_initial_assignment_is_published_once_under_verified_worker(): void
    {
        $intent = $this->admin->table('org.files_directory_intents')->where('company_id', $this->activeCompany)->first();
        self::assertNotNull($intent);
        self::assertNull($intent->published_at);
        self::assertNull($intent->superseded_at);
        self::assertSame(0, $this->admin->table('integration.events')->where('event_id', $intent->id)->count());
        self::assertSame(1, $this->publish($intent));
        self::assertSame(0, $this->publish($intent));
        self::assertNotNull($this->admin->table('org.files_directory_intents')->where('id', $intent->id)->value('published_at'));
        self::assertSame(1, $this->admin->table('integration.events')->where('event_id', $intent->id)->count());
        self::assertSame(1, $this->admin->table('integration.deliveries')->where('event_id', $intent->id)
            ->where('consumer_name', InitialFilesDirectoryPublisher::CONSUMER)->count());
    }

    public function test_stale_seed_role_revision_is_not_published(): void
    {
        $intent = $this->admin->table('org.files_directory_intents')->where('company_id', $this->activeCompany)->first();
        self::assertNotNull($intent);
        $this->admin->table('org.files_directory_intents')->where('id', $intent->id)->update(['role_revision' => $intent->role_revision + 1]);
        self::assertSame(0, $this->publish($intent));
        self::assertNotNull($this->admin->table('org.files_directory_intents')->where('id', $intent->id)->value('superseded_at'));
        self::assertSame(0, $this->admin->table('integration.events')->where('event_id', $intent->id)->count());
    }

    private function publish(object $intent): int
    {
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->app['config']->set('database.connections.tenant_queue.password', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'));
        $this->app['config']->set('database.connections.tenant_queue.sslmode', 'prefer');
        $selection = $this->selection($this->scopeRef(['companyId'=>$this->activeCompany,'actorId'=>$intent->user_id,
            'activeRoleId'=>$intent->role_id,'activeRoleSlug'=>$intent->role_slug,'orgEpoch'=>(string) $this->epoch()]));
        $previousRole = $this->app['config']->get('database.connections.pgsql.username');
        $this->app['config']->set('database.connections.pgsql.username', 'crm_core_worker');
        try {
            return $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:queue'), function (): int {
                $database = $this->app->make(ScopedDatabasePort::class);
                return $database->run(fn () => (new InitialFilesDirectoryPublisher())->publish($database->connection(), $database->scope()));
            });
        } finally {
            $this->app['config']->set('database.connections.pgsql.username', $previousRole);
        }
    }
}
