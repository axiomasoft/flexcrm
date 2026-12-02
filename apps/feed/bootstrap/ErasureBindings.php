<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\{AuthzSnapshot, PgAccessEpochFence, WireActiveSession, WireCall};
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditSignedGrant;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureParticipants;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureContent, PgErasureInventory};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureJobs, PgFinalizeErasure};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\{AuditErasureEvidence, EraseSubjectWireEndpoint, ErasureWireAdmission};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\{CommsErasureParticipants, ErasureWorker, KnowKitErasureReceiptConsumer, WireErasureFiles, WireKnowKitSubjectPurge};
use FlexCrm\Modules\Messenger\Presentation\Http\Erasure\ErasureController;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbRealtimePublisher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Client\Factory;
use RuntimeException;

final class ErasureBindings
{
    public static function register(Application $app): void
    {
        $canonicalize = static fn (string $json): string => (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
        $app->bind(ErasureController::class, static fn ($app): ErasureController => new ErasureController(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            $app->make(SubjectErasureOrchestrator::class), $canonicalize,
        ));
        $app->bind(EraseSubjectWireEndpoint::class, static fn ($app): EraseSubjectWireEndpoint => new EraseSubjectWireEndpoint(
            $app->make(DatabaseManager::class),
            static fn (ConnectionInterface $db, string $token): ErasureWireAdmission => new ErasureWireAdmission(
                $db,
                static fn (WireCall $call): ScopeContext => $app->make(CellProcessScope::class)
                    ->forIdentity($call->context, [$call->context->scopeId], $call->deadline->statementTimeoutMs()),
                static function (ConnectionInterface $tx, WireCall $call, AuthzSnapshot $snapshot, array $grant) use ($app): void {
                    $session = WireActiveSession::from($grant['session_key'] ?? null, $grant['channel'] ?? null, deniedErrorCode: 'audit_session_denied');
                    $app->make(PgAccessEpochFence::class)->assertCurrent($tx, $call->context, $session, $snapshot);
                },
                static fn (): array => $app->make(AuditSignedGrant::class)
                    ->verify($token, 'flexcrm-comms-erasure+jwt', 'access-verification.json', 60),
            ),
        ));
        $app->bindIf(ErasureParticipants::class, static fn ($app) => self::erasureParticipants($app));
        if (!$app->bound(SubjectErasureOrchestrator::class)) {
            $app->bind(SubjectErasureOrchestrator::class, static function ($app): SubjectErasureOrchestrator {
                $db = $app->make(DatabaseManager::class)->connection('pgsql');
                $audit = new AuditErasureEvidence($app->make(AppendAuditRecordAction::class)->handle(...));
                $secrets = new FileSecrets((string) (getenv('COMMS_ERASURE_KEY_DIR') ?: '/run/secrets/comms/erasure'));

                return new SubjectErasureOrchestrator(new PgErasureJobs($db), $app->make(ErasureParticipants::class),
                    new PgFinalizeErasure($db, $audit, $secrets));
            });
        }
        $app->bind(KnowKitErasureReceiptConsumer::class, static fn ($app) => new KnowKitErasureReceiptConsumer(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            static fn (EventEnvelope $event): ScopeContext => CellRuntimeBindings::workerScope($app, $event->accountId, $event->scopeId),
        ));
        $app->bind(ErasureWorker::class, static fn ($app) => new ErasureWorker(
            new PgErasureJobs($app->make(DatabaseManager::class)->connection('pgsql')),
            $app->make(SubjectErasureOrchestrator::class),
            static fn (ScopeContext $scope): string => CellRuntimeBindings::wireIdentity($app, $scope, 'ai')->actorId,
        ));
    }

    private static function erasureParticipants(Application $app): CommsErasureParticipants
    {
        $db = $app->make(DatabaseManager::class)->connection('pgsql');
        $wire = $app->make(WireClient::class);

        return new CommsErasureParticipants(
            new PgErasureInventory($db),
            new PgErasureContent($db, $app->make(\Chatom\Messages\Contracts\Messages::class)),
            $app->make(RealtimeSessions::class),
            $app->make(RealtimePublisherPort::class),
            new WireErasureFiles($wire),
            new WireKnowKitSubjectPurge($wire),
            new FileSecrets((string) (getenv('COMMS_ERASURE_KEY_DIR') ?: '/run/secrets/comms/erasure')),
            static fn (ScopeContext $scope, string $peer) => CellRuntimeBindings::wireIdentity($app, $scope, $peer),
            static function () use ($app): void {
                $app->make(ConnectionHygiene::class)->assertIdle();
                $app->make(ReverbRealtimePublisher::class)->probe();
                $redis = $app->make('redis');
                $redis->connection('reverb_state')->ping();
                $redis->connection('cache')->ping();
                foreach ([
                    'FLEXCRM_FILES_WIRE_ORIGIN' => '/internal/v1/files/nodes/request-erasure',
                    'FLEXCRM_AI_WIRE_ORIGIN' => WireKnowKitSubjectPurge::PATH,
                ] as $setting => $path) {
                    $origin = (string) getenv($setting);
                    if (preg_match('#\Ahttps?://(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?\z#D', $origin) !== 1) {
                        throw new RuntimeException('An erasure cell origin is unavailable.');
                    }
                    $http = $app->make(Factory::class)->connectTimeout(0.5)->timeout(2)->withoutRedirecting();
                    $ready = $http->get($origin.'/ready');
                    $routes = $http->send('OPTIONS', $origin.$path);
                    if (!$ready->successful() || !$routes->successful()
                        || !in_array('POST', preg_split('/\s*,\s*/', $routes->header('Allow') ?? ''), true)) {
                        throw new RuntimeException('An erasure cell is unavailable.');
                    }
                }
            },
        );
    }
}
