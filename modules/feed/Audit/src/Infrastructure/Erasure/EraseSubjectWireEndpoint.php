<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final readonly class EraseSubjectWireEndpoint
{
    public const string PATH = '/internal/v1/erasure/erase-subject-data';
    public const string OPERATION = 'feed.erasure.erase_subject_data';

    /** @param Closure(ConnectionInterface, string): ErasureWireAdmission $admissionFor */
    public function __construct(private DatabaseManager $database, private Closure $admissionFor) {}

    public function handle(Request $request): Response
    {
        $protocol = new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'feed',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets((string) (getenv('FEED_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/feed/wire'))),
        );
        $wireRequest = new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent());
        $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
        $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());

        if (strlen($request->getContent()) > 4096) {
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Validation, 'audit.erasure_request_too_large', 'Erasure request payload is too large.', httpStatusOverride: 413),
                $protocol,
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }
        $tokens = $request->headers->all('FlexCrm-Erasure-Authorization');
        if (count($tokens) !== 1 || strlen($tokens[0]) > 4096) {
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Authorization, 'audit.erasure_access_denied', 'Missing erasure authorization header.'),
                $protocol,
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }
        $db = $this->database->connection('pgsql');
        $jobs = new PgErasureJobs($db);
        $admission = ($this->admissionFor)($db, $tokens[0]);
        $scope = null;
        $kernel = new WireKernel($protocol, $db, new WireCommandStore('audit', 'sys_audit_wire_commands', false),
            $admission, $admission, static function (WireCall $call) use ($admission, &$scope) {
                return $scope = $admission->scope($call);
            });
        $result = $kernel->handle($wireRequest,
            new WireOperation(self::OPERATION, 'POST', self::PATH),
            static function (WireCall $call) use ($jobs, &$scope): WireResult {
                try {
                    $job = $jobs->persist($scope, ErasureRequest::from($call->operationId, (array) $call->payload()));
                } catch (DomainProblem $e) {
                    throw new WireError($e->errorCode, $e->httpStatus(), 'The erasure request was rejected.');
                }

                return WireResult::applied((object) ['id' => $job['id'], 'status' => $job['status']], 202);
            });

        return new Response($result->body, $result->status, $result->headers);
    }
}
