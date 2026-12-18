<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Tests\OfficeFiles\Feature\DocumentVault\ProjectFilesCase;
use Illuminate\Contracts\Http\Kernel;

require_once __DIR__.'/DocumentVault/ProjectWireAdmissionTest.php';

final class OwnerOperationDeliveryTest extends ProjectFilesCase
{
    public function testRuntimeCannotAdvanceAclAndWorkerReturnsAnAuthenticatedReplay(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $drive = $this->ensure()->drive_id;
            ++$this->versions['policy_epoch'];
            $this->publishTariff(false);
            self::assertNull($this->ensure(status: 503, replayed: false));
            $this->operation = UuidV7::generate();
            $this->key = UuidV7::generate();
            $command = [
                'projectId' => $this->project, 'resourceId' => $drive, 'nextEpoch' => 7,
                'decision' => 'revoke', 'operationId' => $this->operation,
            ];
            $this->app['config']->set('database.redis.files_owner.username', null);
            [$sender, $wire, $request] = $this->signed($command, self::FENCE);
            $failure = $this->app->make(Kernel::class)->handle($request);
            self::assertSame(503, $failure->getStatusCode());
            self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($wire, 'files',
                new WireResponse(503, $failure->headers->all(), $failure->getContent()))->result->outcome);
            self::assertSame(0, $this->admin->table('files.v_drives')->where('id', $drive)->value('acl_sync_epoch'));

            // This database was proved by TestResourceGuard in withWorkspace. Only CONNECT is added.
            $database = $this->fixture['database'];
            $this->admin->statement('GRANT CONNECT ON DATABASE "'.$database.'" TO office_files_worker');
            $first = $this->deliver($command, 200);
            self::assertSame(7, $first->appliedEpoch);
            self::assertSame($this->project, $first->projectId);
            self::assertSame($drive, $first->resourceId);
            self::assertSame($this->operation, $first->operationId);
            self::assertEquals($first, $this->deliver($command, 200, true));
            $this->deliver(['decision' => 'archive'] + $command, 409);
            self::assertSame(7, $this->admin->table('files.v_drives')->where('id', $drive)->value('acl_sync_epoch'));
            self::assertSame('active', $this->admin->table('files.v_drives')->where('id', $drive)->value('status'));
            self::assertSame(1, $this->admin->table('files.files_wire_commands')->where('operation_name', 'files.projects.fence')->count());
        });
    }

    private function deliver(array $command, int $status, bool $replayed = false): ?object
    {
        $tls = getenv('FLEXCRM_TEST_FILES_OWNER_TLS_DIR');
        self::assertIsString($tls, 'An isolated Redis TLS fixture with separate HTTP and worker ACLs is required.');
        self::assertFileExists($tls.'/ca.pem');
        $binding = $this->fixture['binding'];
        $this->app['config']->set([
            'database.redis.files_owner.username' => 'files_owner_http',
            'database.redis.files_owner.password' => trim(file_get_contents($tls.'/http')),
            'database.redis.files_owner.host' => '127.0.0.1',
            'database.redis.files_owner.port' => 6514,
            'database.redis.files_owner.context.stream.cafile' => $tls.'/ca.pem',
        ]);
        $worker = proc_open([PHP_BINARY, 'apps/files/artisan', 'files:owner:consume', '--once'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
        ], $pipes, dirname(__DIR__, 4), array_replace(getenv(), [
            'DB_DATABASE' => $this->fixture['database'], 'DB_HOST' => getenv('TEST_PGHOST'), 'DB_PORT' => getenv('TEST_PGPORT'),
            'DB_USERNAME' => 'office_files_worker', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_WORKER'),
            'FILES_WIRE_KEY_DIR' => $this->fixture['mount'], 'FILES_ACCOUNT_ID' => $binding['account_id'],
            'FILES_TENANT_INCARNATION' => $binding['incarnation'], 'FILES_TENANT_RESOURCE_REF' => $binding['resource_ref'],
            'FILES_TENANT_RECOVERY_GENERATION' => $binding['recovery_generation'],
            'FILES_OWNER_REDIS_HOST' => '127.0.0.1', 'FILES_OWNER_REDIS_PORT' => '6514', 'FILES_OWNER_REDIS_CA' => $tls.'/ca.pem',
            'FILES_OWNER_REDIS_USER' => 'files_owner_worker', 'FILES_OWNER_REDIS_PASSWORD' => trim(file_get_contents($tls.'/worker')),
        ]));
        try {
            [$sender, $wire, $request] = $this->signed($command, self::FENCE);
            $reply = $this->app->make(Kernel::class)->handle($request);
        } finally {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($worker), $stdout);
        }
        self::assertSame($status, $reply->getStatusCode(), $reply->getContent());
        $receipt = $sender->verifyResponse($wire, 'files', new WireResponse(
            $reply->getStatusCode(), $reply->headers->all(), $reply->getContent(),
        ));
        self::assertSame($status, $receipt->result->status);
        self::assertSame($replayed, $receipt->replayed);

        return $receipt->result->data;
    }
}
