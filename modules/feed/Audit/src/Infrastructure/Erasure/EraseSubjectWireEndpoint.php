<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use Closure;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Audit\Domain\AuditProblem;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EraseSubjectWireEndpoint
{
    public const string PATH = '/internal/v1/comms/erase-subject-data';

    /** @param Closure(ConnectionInterface, string): ErasureWireAdmission $admissionFor */
    public function __construct(private DatabaseManager $database, private Closure $admissionFor) {}

    public function handle(Request $request): Response
    {
        if (strlen($request->getContent()) > 4096) {
            throw new AuditProblem(413, 'erasure_request_too_large');
        }
        $tokens = $request->headers->all('X-FlexCrm-Erasure-Authorization');
        if (count($tokens) !== 1 || strlen($tokens[0]) > 4096) {
            throw new AuditProblem(403, 'erasure_access_denied');
        }
        $db = $this->database->connection('pgsql');
        $jobs = new PgErasureJobs($db);
        $admission = ($this->admissionFor)($db, $tokens[0]);
        $protocol = new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'feed',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai', 'comms'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets((string) (getenv('FEED_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/feed/wire'))),
        );
        $scope = null;
        $kernel = new WireKernel($protocol, $db, new WireCommandStore('audit', 'sys_audit_wire_commands', false),
            $admission, $admission, static function (WireCall $call) use ($admission, &$scope) {
                return $scope = $admission->scope($call);
            });
        $result = $kernel->handle(new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent()),
            new WireOperation('comms.comms.erase_subject_data', 'POST', self::PATH),
            static function (WireCall $call) use ($jobs, &$scope): WireResult {
                try {
                    $job = $jobs->persist($scope, ErasureRequest::from($call->operationId, (array) $call->payload()));
                } catch (AuditProblem $e) {
                    throw new WireError($e->problemCode, $e->status, 'The erasure request was rejected.');
                }

                return WireResult::applied((object) ['id' => $job['id'], 'status' => $job['status']], 202);
            });

        return new Response($result->body, $result->status, $result->headers);
    }
}
