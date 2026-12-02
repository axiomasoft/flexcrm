<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Http\ProblemExceptionHandler;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
            $signed = $projector->toSignedWireRejection(
                $problem, $receiver, $headers, self::TRACE_ID, 'POST', '/internal/v1/sales/deals/resolve', $body,
            );

            self::assertSame($problem->httpStatus(), $signed['status']);
            self::assertSame(WireOutcome::NotApplied->value, $signed['outcome']);
            $envelope = json_decode($signed['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('request_rejection', $envelope['envelope_kind']);
            self::assertSame('not_applied', $envelope['outcome']);
            self::assertSame($problem->isRetryable(), $envelope['problem']['retryable']);
            self::assertNotSame('', $signed['headers']['FlexCrm-Signature']);
            self::assertSame($signed['headers']['FlexCrm-Signature'], $envelope['signature_hmac_sha256']);

            $receipt = $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/sales/deals/resolve', $headers, $body),
                'crm',
                new WireResponse($signed['status'], $signed['headers'], $signed['body']),
            );
            self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome, 'Caller must authenticate the HMAC rejection.');

            $tampered = $caller->verifyResponse(
                new WireRequest('POST', '/internal/v1/sales/deals/resolve', $headers, $body),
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

    public function testNegativeProductionNeverExposesDebugAndPrefixIsValidated(): void
    {
        self::assertFalse(ProblemProjectorConfig::forEnvironment('production', 'urn:flexcrm:error:', exposeDebugDetails: true)->exposeDebugDetails);
        self::assertTrue(ProblemProjectorConfig::forEnvironment('local', 'urn:flexcrm:error:', exposeDebugDetails: true)->exposeDebugDetails);
        self::assertSame('urn:chassis:error:', (new ProblemProjectorConfig())->errorUrnPrefix);

        $this->expectException(\InvalidArgumentException::class);
        $config = new ProblemProjectorConfig('https://example.test/errors/');
        self::fail('Invalid prefix accepted: '.$config->errorUrnPrefix);
    }
}
