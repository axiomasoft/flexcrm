<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;
use Throwable;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

#[Group('postgres')]
final class EntityDiscussionsPostgresTest extends ServiceComponentTestCase
{
    public function testFiveProcessesCanPostTheFirstCommentWithoutAnOrphan(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'The PostgreSQL race qualification requires pcntl.');
        $db = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $binding = $db->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $access = new MessengerAccess(new ScopeContext(
            'flexcrm', Fixture::ACCOUNT, $binding->incarnation, Fixture::COMPANY_A, ScopeMode::Scoped, [Fixture::COMPANY_A],
            Fixture::ACTOR, Fixture::ROLE, SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation, $binding->protocol, $binding->owner_id,
            ),
        ), false, []);
        $entity = new EntityReference('deal', (string) Uuid::uuid7());
        $authority = $this->createStub(EntityAclAuthority::class);
        $authority->method('evaluate')->willReturn(new EntityAccessDecision(true, false, [Fixture::ACTOR => 'creator']));
        $this->app->instance(EntityAclAuthority::class, $authority);
        $this->app->instance(EntityAclCache::class, $this->createStub(EntityAclCache::class));
        $before = $this->counts($access, $entity);
        $this->app->make(DatabaseManager::class)->purge('pgsql');

        $workers = [];
        for ($number = 0; $number < 5; $number++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair);
            [$parent, $child] = $pair;
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                foreach ($workers as $inherited) {
                    fclose($inherited);
                }
                try {
                    if (fread($child, 1) !== '1') {
                        exit(2);
                    }
                    $this->app->make(EntityDiscussionMessages::class)->send($access, $entity, 'first comment '.$number, (string) Uuid::uuid7(), null);
                    exit(0);
                } catch (Throwable $failure) {
                    fwrite(STDERR, $failure->getCode().' '.$failure->getMessage().PHP_EOL);
                    exit(1);
                }
            }
            fclose($child);
            $workers[$pid] = $parent;
        }
        foreach ($workers as $signal) {
            fwrite($signal, '1');
            fclose($signal);
        }
        $statuses = [];
        foreach (array_keys($workers) as $pid) {
            pcntl_waitpid($pid, $status);
            $statuses[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
        }

        self::assertSame([0, 0, 0, 0, 0], $statuses);
        $after = $this->counts($access, $entity);
        self::assertSame($before['channels'] + 1, $after['channels']);
        self::assertSame(1, $after['mappings']);
        self::assertSame(5, $after['messages']);
        self::assertSame($before['orphans'], $after['orphans']);
    }

    private function counts(MessengerAccess $access, EntityReference $entity): array
    {
        return $this->app->make(MessengerTransaction::class)->run($access->scope, function () use ($access, $entity): array {
            $db = $this->app->make(DatabaseManager::class)->connection('pgsql');
            $mappings = $db->table('messenger.msg_entity_channels')->where('company_id', $access->companyId)
                ->where('entity_type', $entity->type)->where('entity_id', $entity->id);
            $channelId = $mappings->value('chatom_channel_id');

            return [
                'channels' => $db->table('messenger.chatom_ent_channels')->where('created_by_id', $access->actorId)->count(),
                'mappings' => $mappings->count(),
                'messages' => $channelId === null ? 0 : $db->table('messenger.chatom_ent_messages')->where('channel_id', $channelId)->count(),
                'orphans' => $db->table('messenger.chatom_ent_channels as channel')
                    ->leftJoin('messenger.msg_entity_channels as entity', 'entity.chatom_channel_id', '=', 'channel.id')
                    ->where('channel.created_by_id', $access->actorId)->whereNull('entity.id')->count(),
            ];
        });
    }
}
