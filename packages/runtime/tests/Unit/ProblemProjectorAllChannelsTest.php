<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Database\CrossModuleTransactionException;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use FlexChassis\Kernel\Database\UnsafeMigrationDownException;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\StateMachine\InvalidTransitionException;
use FlexChassis\Outbox\Consumer\OutOfOrderDeliveryException;
use FlexChassis\Outbox\Consumer\WorkerLeaseLostException;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Outbox\Intent\CustodyCasConflictException;
use FlexChassis\Outbox\Intent\CustodyDigestMismatchException;
use FlexChassis\Outbox\Intent\InvalidIntentTransitionException;
use FlexChassis\Outbox\Writer\OutboxEnvelopeMismatchException;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Outbox\Writer\OutboxTransactionRequiredException;
use FlexChassis\Runtime\Http\ProblemExceptionHandler;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Server\CommandInProgressException;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class ProblemProjectorAllChannelsTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    public function testPositiveRestProjectionIsRfc9457V2WithLegacyCodeAndViolations(): void
    {
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));
        $problem = new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.deal_amount_invalid',
            detail: 'Deal amount must be positive.',
            context: ['max_amount' => 1000, 'password' => 'leak', 'note' => 'SQLSTATE[42501] denied', 'ids' => ['a', 'b']],
            violations: [new FieldViolation('/amount', 'minimum', 'Must be greater than zero.')],
            legacyCode: 'sales_deal_amount_invalid',
        );

        $payload = $projector->toRestPayload($problem, self::TRACE_ID, '/api/v1/sales/deals');

        self::assertSame('urn:flexcrm:error:sales:deal_amount_invalid', $payload['type']);
        self::assertSame('Deal amount invalid', $payload['title']);
        self::assertSame(422, $payload['status']);
        self::assertSame('Deal amount must be positive.', $payload['detail']);
        self::assertSame('/api/v1/sales/deals', $payload['instance']);
        self::assertSame('sales.deal_amount_invalid', $payload['error_code']);
        self::assertSame('sales_deal_amount_invalid', $payload['legacy_error_code']);
        self::assertSame(self::TRACE_ID, $payload['trace_id']);
        self::assertFalse($payload['retryable']);
        self::assertSame([['pointer' => '/amount', 'code' => 'minimum', 'detail' => 'Must be greater than zero.']], $payload['violations']);
        self::assertSame(['max_amount' => 1000, 'ids' => ['a', 'b']], $payload['context']);
        self::assertMatchesRegularExpression('/\Aurn:flexcrm:error:[a-z][a-z0-9_]{1,23}:[a-z][a-z0-9_]{1,63}\z/', $payload['type']);

        $response = $projector->toRestResponse($problem, self::TRACE_ID);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $decoded = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:flexcrm:error:sales:deal_amount_invalid', $decoded['type']);

        $withoutLegacy = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:', emitLegacyV1Code: false));
        self::assertArrayNotHasKey('legacy_error_code', $withoutLegacy->toRestPayload($problem, self::TRACE_ID));
    }

    public function testPositiveSignedWireRejectionIsVerifiableNotApplied(): void
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm'], 'central'), $keys);
        $caller = new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm'], 'central'), $keys);
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));

        $headers = [
            'FlexCrm-Signature' => 'caller-signature',
            'FlexCrm-Operation-Id' => '0195f0a4-7b1c-7cc2-9d55-0a1b2c3d4e5f',
            'Traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
        ];
        $body = '{"items":[]}';

        foreach ([
            new DomainProblem(ProblemCategory::Authorization, 'access.permission_denied', 'Permission denied.'),
            new DomainProblem(ProblemCategory::Unavailable, 'tenancy.binding_unavailable', 'Binding unavailable.', retryAfterSeconds: 3),
        ] as $problem) {
            $wireRequest = new WireRequest('POST', '/internal/v1/sales/deals/resolve', $headers, $body);
            $signed = $projector->toSignedWireRejection($problem, $receiver, $wireRequest, self::TRACE_ID);

            self::assertSame($problem->httpStatus(), $signed['status']);
            self::assertSame(WireOutcome::NotApplied->value, $signed['outcome']);
            $envelope = json_decode($signed['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('request_rejection', $envelope['envelope_kind']);
            self::assertSame('not_applied', $envelope['outcome']);
            self::assertSame($problem->isRetryable(), $envelope['problem']['retryable']);
            self::assertNotSame('', $signed['headers']['FlexCrm-Signature']);
            self::assertSame($signed['headers']['FlexCrm-Signature'], $envelope['signature_hmac_sha256']);

            $receipt = $caller->verifyResponse(
                $wireRequest,
                'crm',
                new WireResponse($signed['status'], $signed['headers'], $signed['body']),
            );
            self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome, 'Caller must authenticate the HMAC rejection.');

            $wrongPath = $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/other', $headers, $body),
                'crm',
                new WireResponse($signed['status'], $signed['headers'], $signed['body']),
            );
            self::assertSame(WireOutcome::Unknown, $wrongPath->result->outcome, 'Signature must bind exact path.');

            $tampered = $caller->verifyResponse(
                $wireRequest,
                'crm',
                new WireResponse($signed['status'], $signed['headers'], str_replace('not_applied', 'applied', $signed['body'])),
            );
            self::assertSame(WireOutcome::Unknown, $tampered->result->outcome);
        }
    }

    public function testPositiveMcpProjectionIsStructuredIsError(): void
    {
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error'));
        $problem = new DomainProblem(ProblemCategory::NotFound, 'sales.deal_not_found', 'Deal not found.');

        $mcp = $projector->toMcpError($problem, self::TRACE_ID);

        self::assertTrue($mcp['isError']);
        self::assertSame('urn:flexcrm:error:sales:deal_not_found', $mcp['structuredContent']['type']);
        self::assertSame(404, $mcp['structuredContent']['status']);
        self::assertSame([['type' => 'text', 'text' => 'Deal not found.']], $mcp['content']);
    }

    public function testNegativeRawExceptionBecomesSafe500WithoutLeaks(): void
    {
        $handler = new ProblemExceptionHandler(new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:', exposeDebugDetails: true)));
        $failure = new RuntimeException('SQLSTATE[42501]: secret_token=abc password=hunter2');

        $problem = $handler->toProblem($failure);
        self::assertSame(500, $problem->httpStatus());
        self::assertSame('internal.unexpected_error', $problem->errorCode);

        $response = $handler->render($failure, Request::create('/api/v1/sales/deals', 'POST'));
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $content = (string) $response->getContent();
        $payload = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SQLSTATE', $payload['detail']);
        self::assertStringNotContainsString('secret_token', $payload['detail']);
        self::assertStringNotContainsString('SQLSTATE', $content);
        self::assertStringNotContainsString('secret_token', $content);
        self::assertStringNotContainsString('hunter2', $content);
        self::assertStringNotContainsString('.php', $content);
        self::assertSame('urn:flexcrm:error:internal:unexpected_error', $payload['type']);

        $notFound = $handler->render(new NotFoundHttpException('No query results for model [Secret\\Model] 42'));
        self::assertSame(404, $notFound->getStatusCode());
        self::assertStringNotContainsString('Secret', (string) $notFound->getContent());
    }

    public function testPositiveRegisteredHandlerRoutesWireAndMcpAndPreservesHttpStatusesAndHeaders(): void
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm'], 'central'), $keys);
        $caller = new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm'], 'central'), $keys);
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));
        $problemHandler = new ProblemExceptionHandler($projector, 'urn:flexcrm:error:', wire: $receiver);

        $app = new Application();
        $laravelHandler = new Handler($app);
        $exceptions = new \Illuminate\Foundation\Configuration\Exceptions($laravelHandler);
        ProblemExceptionHandler::register($exceptions, static fn (): ProblemExceptionHandler => $problemHandler);

        // Wire exception -> signed Wire rejection bound to exact method, path, headers, body.
        $wireHeaders = [
            'FlexCrm-Signature' => 'caller-sig',
            'FlexCrm-Operation-Id' => '0195f0a4-7b1c-7cc2-9d55-0a1b2c3d4e5f',
            'Traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
        ];
        $wireBody = '{"deal_id":"d-1"}';
        $wireHttpRequest = Request::create('/internal/v1/sales/deals/get', 'POST', server: [
            'HTTP_FLEXCRM_SIGNATURE' => $wireHeaders['FlexCrm-Signature'],
            'HTTP_FLEXCRM_OPERATION_ID' => $wireHeaders['FlexCrm-Operation-Id'],
            'HTTP_TRACEPARENT' => $wireHeaders['Traceparent'],
        ], content: $wireBody);
        ProblemExceptionHandler::setWireExecutionPhase($wireHttpRequest, ProblemExceptionHandler::WIRE_PHASE_TX0);
        $wireResponse = $laravelHandler->render($wireHttpRequest, new RuntimeException('SQLSTATE[42501]: leak'));
        self::assertSame(500, $wireResponse->getStatusCode());
        $wireReceipt = $caller->verifyResponse(
            new WireRequest('POST', '/internal/v1/sales/deals/get', $wireHeaders, $wireBody),
            'crm',
            new WireResponse($wireResponse->getStatusCode(), $wireResponse->headers->all(), (string) $wireResponse->getContent()),
        );
        self::assertSame(WireOutcome::NotApplied, $wireReceipt->result->outcome);

        // MCP exception -> CallToolResult { isError: true } with structuredContent.
        $mcpHttpRequest = Request::create('/mcp/v1', 'POST', server: [
            'HTTP_TRACEPARENT' => $wireHeaders['Traceparent'],
        ], content: '{}');
        $mcpResponse = $laravelHandler->render($mcpHttpRequest, new RuntimeException('secret_token=xyz'));
        self::assertSame(500, $mcpResponse->getStatusCode());
        self::assertSame('application/json', $mcpResponse->headers->get('Content-Type'));
        $mcpPayload = json_decode((string) $mcpResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($mcpPayload['isError']);
        self::assertSame('urn:flexcrm:error:internal:unexpected_error', $mcpPayload['structuredContent']['type']);
        self::assertStringNotContainsString('secret_token', (string) $mcpResponse->getContent());

        // HttpExceptionInterface: preserve 405 + Allow, 429 + Retry-After, 502, 504.
        $methodNotAllowed = $laravelHandler->render(
            Request::create('/api/v1/sales/deals', 'DELETE'),
            new MethodNotAllowedHttpException(['GET', 'POST'], 'Method DELETE not allowed'),
        );
        self::assertSame(405, $methodNotAllowed->getStatusCode());
        self::assertSame('GET, POST', $methodNotAllowed->headers->get('Allow'));

        $rateLimited = $laravelHandler->render(
            Request::create('/api/v1/sales/deals', 'POST'),
            new TooManyRequestsHttpException(42, 'Slow down'),
        );
        self::assertSame(429, $rateLimited->getStatusCode());
        self::assertSame('42', $rateLimited->headers->get('Retry-After'));
        $rateLimitedBody = json_decode((string) $rateLimited->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(42, $rateLimitedBody['retry_after_seconds']);

        $badGateway = $laravelHandler->render(
            Request::create('/api/v1/sales/deals', 'GET'),
            new HttpException(502, 'upstream broke'),
        );
        self::assertSame(502, $badGateway->getStatusCode());
        self::assertSame(502, json_decode((string) $badGateway->getContent(), true, flags: JSON_THROW_ON_ERROR)['status']);

        $gatewayTimeout = $laravelHandler->render(
            Request::create('/api/v1/sales/deals', 'GET'),
            new HttpException(504, 'upstream timed out'),
        );
        self::assertSame(504, $gatewayTimeout->getStatusCode());
        self::assertSame(504, json_decode((string) $gatewayTimeout->getContent(), true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    public function testNegativeWirePostCommitOrUnknownPhaseDoesNotSignNotApplied(): void
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm'], 'central'), $keys);
        $caller = new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm'], 'central'), $keys);
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));
        $handler = new ProblemExceptionHandler($projector, 'urn:flexcrm:error:', wire: $receiver);

        $wireHeaders = [
            'FlexCrm-Signature' => 'caller-sig',
            'FlexCrm-Operation-Id' => '0195f0a4-7b1c-7cc2-9d55-0a1b2c3d4e5f',
            'Traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
        ];
        $wireBody = '{"deal_id":"d-1"}';
        $makeRequest = static fn (): Request => Request::create('/internal/v1/sales/deals/create', 'POST', server: [
            'HTTP_FLEXCRM_SIGNATURE' => $wireHeaders['FlexCrm-Signature'],
            'HTTP_FLEXCRM_OPERATION_ID' => $wireHeaders['FlexCrm-Operation-Id'],
            'HTTP_TRACEPARENT' => $wireHeaders['Traceparent'],
        ], content: $wireBody);

        // 1. Unknown/unset phase & post-commit phases MUST NOT sign `not_applied`
        foreach ([null, ProblemExceptionHandler::WIRE_PHASE_POST_COMMIT, ProblemExceptionHandler::WIRE_PHASE_TX0_POST, 'committed'] as $phase) {
            $request = $makeRequest();
            if ($phase !== null) {
                ProblemExceptionHandler::setWireExecutionPhase($request, $phase);
            }
            $response = $handler->render(new RuntimeException('Post-commit projection failed'), $request);
            self::assertSame(500, $response->getStatusCode());
            self::assertNull($response->headers->get('FlexCrm-Signature'));
            self::assertStringNotContainsString('not_applied', (string) $response->getContent());

            $receipt = $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/sales/deals/create', $wireHeaders, $wireBody),
                'crm',
                new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent()),
            );
            self::assertSame(WireOutcome::Unknown, $receipt->result->outcome);
        }

        // 2. Post-commit DomainProblem also MUST NOT sign `not_applied`
        $postCommitProblemReq = $makeRequest();
        ProblemExceptionHandler::setWireExecutionPhase($postCommitProblemReq, ProblemExceptionHandler::WIRE_PHASE_POST_COMMIT);
        $postCommitProblemResp = $handler->render(
            new DomainProblem(ProblemCategory::Internal, 'projection.failed', 'Projection failed.'),
            $postCommitProblemReq,
        );
        self::assertNull($postCommitProblemResp->headers->get('FlexCrm-Signature'));
        self::assertSame(
            WireOutcome::Unknown,
            $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/sales/deals/create', $wireHeaders, $wireBody),
                'crm',
                new WireResponse($postCommitProblemResp->getStatusCode(), $postCommitProblemResp->headers->all(), (string) $postCommitProblemResp->getContent()),
            )->result->outcome,
        );

        // 3. Explicit uncommitted phases sign `not_applied`
        foreach ([
            ProblemExceptionHandler::WIRE_PHASE_PRE_DISPATCH,
            ProblemExceptionHandler::WIRE_PHASE_TX0,
            ProblemExceptionHandler::WIRE_PHASE_PRE_COMMIT,
            ProblemExceptionHandler::WIRE_PHASE_TX1_ROLLED_BACK,
            ProblemExceptionHandler::WIRE_PHASE_READ_ONLY,
        ] as $uncommittedPhase) {
            $request = $makeRequest();
            ProblemExceptionHandler::setWireExecutionPhase($request, $uncommittedPhase);
            $response = $handler->render(new RuntimeException('Pre-commit failure'), $request);
            $receipt = $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/sales/deals/create', $wireHeaders, $wireBody),
                'crm',
                new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent()),
            );
            self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        }
    }

    public function testNegativeProductionNeverExposesDebugAndPrefixIsValidated(): void
    {
        self::assertFalse(ProblemProjectorConfig::forEnvironment('production', 'urn:flexcrm:error:', exposeDebugDetails: true)->exposeDebugDetails);
        self::assertTrue(ProblemProjectorConfig::forEnvironment('local', 'urn:flexcrm:error:', exposeDebugDetails: true)->exposeDebugDetails);
        self::assertSame('urn:chassis:error:', (new ProblemProjectorConfig())->errorUrnPrefix);

        $this->expectException(\InvalidArgumentException::class);
        $config = new ProblemProjectorConfig('https://example.test/errors/');
        self::fail('Invalid prefix accepted: '.$config->errorUrnPrefix);
    }

    public function testPositiveRing0ExceptionsProjectAcrossAllChannels(): void
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm'], 'central'), $keys);
        $caller = new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm'], 'central'), $keys);
        $wireRequest = new WireRequest('POST', '/internal/v1/sales/deals/resolve', [
            'FlexCrm-Signature' => 'caller-signature',
            'FlexCrm-Operation-Id' => '0195f0a4-7b1c-7cc2-9d55-0a1b2c3d4e5f',
            'Traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
        ], '{"items":[]}');

        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:chassis:error:'));
        $handler = new ProblemExceptionHandler($projector, 'urn:chassis:error:');

        $cases = [
            [new CrossModuleTransactionException('tx'), 'chassis.cross_module_transaction', 500],
            [new DirectStateMutationException('mut'), 'chassis.direct_state_mutation', 500],
            [new TenantBindingMismatchException('bind'), 'chassis.tenant_binding_mismatch', 403],
            [new TenantConnectionLostException('lost'), 'chassis.tenant_connection_lost', 503],
            [new TenantContextSwitchException('switch'), 'chassis.tenant_context_switch', 500],
            [new UnsafeMigrationDownException('down'), 'chassis.unsafe_migration_down', 500],
            [new InvalidTransitionException('order', 'draft', 'closed', ['open']), 'chassis.invalid_state_transition', 409],
            [new OutOfOrderDeliveryException('ooo'), 'outbox.out_of_order_delivery', 409],
            [new WorkerLeaseLostException('lease'), 'outbox.worker_lease_lost', 409],
            [new RuntimePoisonedException('poison'), 'outbox.runtime_poisoned', 503],
            [new CustodyCasConflictException('cas'), 'outbox.custody_cas_conflict', 409],
            [new CustodyDigestMismatchException('digest'), 'outbox.custody_digest_mismatch', 409],
            [new InvalidIntentTransitionException('intent'), 'outbox.invalid_intent_transition', 409],
            [new OutboxEnvelopeMismatchException('env'), 'outbox.envelope_mismatch', 500],
            [new OutboxIoInTransactionException('io'), 'outbox.io_in_transaction', 500],
            [new OutboxTransactionRequiredException('req'), 'outbox.transaction_required', 500],
            [new WireInTransactionException(), 'wire.call_in_transaction', 500],
            [WireTransportException::unavailable(), 'wire.transport_failure', 503],
            [new DuplicateJsonKeyException(), 'wire.duplicate_json_key', 400],
            [new CommandInProgressException(), 'wire.command_in_progress', 409],
            [new PolicyEpochDriftException(), 'wire.policy_epoch_drift', 412],
        ];

        foreach ($cases as [$exception, $expectedCode, $expectedStatus]) {
            $problem = $handler->toProblem($exception);
            self::assertSame($expectedCode, $problem->errorCode);
            self::assertSame($expectedStatus, $problem->httpStatus());

            $rest = $projector->toRestPayload($problem, self::TRACE_ID);
            self::assertSame($expectedCode, $rest['error_code']);
            self::assertSame($expectedStatus, $rest['status']);

            $signed = $projector->toSignedWireRejection($problem, $receiver, $wireRequest, self::TRACE_ID);
            self::assertSame($expectedStatus, $signed['status']);
            self::assertSame(WireOutcome::NotApplied->value, $signed['outcome']);
            self::assertNotSame('', $signed['headers']['FlexCrm-Signature'] ?? '');
            $wireEnvelope = json_decode($signed['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(str_replace('.', '_', $expectedCode), $wireEnvelope['problem']['error_code']);
            self::assertSame($signed['headers']['FlexCrm-Signature'], $wireEnvelope['signature_hmac_sha256']);
            $receipt = $caller->verifyResponse(
                $wireRequest,
                'crm',
                new WireResponse($signed['status'], $signed['headers'], $signed['body']),
            );
            self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);

            $mcp = $projector->toMcpError($problem, self::TRACE_ID);
            self::assertTrue($mcp['isError']);
            self::assertSame($expectedCode, $mcp['structuredContent']['error_code']);
        }
    }
}
