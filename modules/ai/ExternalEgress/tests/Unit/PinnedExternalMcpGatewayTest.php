<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\ExternalEgress\Application\Services\PinnedExternalMcpGateway;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalMcpPinnedTool;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalTrustTaintMark;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Http\ProxymaStreamableHttpMcpClient;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Security\AntiSsrfProfileValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/modules/ai/ExternalEgress/src/Domain/ValueObjects/ExternalTrustTaintMark.php',
    '/modules/ai/ExternalEgress/src/Domain/ValueObjects/ExternalMcpPinnedTool.php',
    '/modules/ai/ExternalEgress/src/Domain/Contracts/ExternalMcpTransport.php',
    '/modules/ai/ExternalEgress/src/Infrastructure/Security/AntiSsrfProfileValidator.php',
    '/modules/ai/ExternalEgress/src/Infrastructure/Http/ProxymaStreamableHttpMcpClient.php',
    '/modules/ai/ExternalEgress/src/Application/Services/PinnedExternalMcpGateway.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class PinnedExternalMcpGatewayTest extends TestCase
{
    private const string ENDPOINT_URL = 'https://mcp.partner-diadoc.ru/mcp';
    private const string PROFILE = 'partner_diadoc_mcp';
    private const string RESOURCE = 'https://mcp.partner-diadoc.ru/mcp';

    #[Test]
    public function forwardsVerifiedToolAndMarksResultExternalPartnerUntrusted(): void
    {
        $descriptor = [
            'name' => 'diadoc_get_document_status',
            'description' => 'Read document delivery status from Diadoc.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['document_id'],
                'properties' => [
                    'document_id' => ['type' => 'string'],
                ],
            ],
        ];
        $pinnedSha = ExternalMcpPinnedTool::computeSchemaSha256(
            $descriptor['name'],
            $descriptor['description'],
            $descriptor['inputSchema'],
        );

        // Even if manifest attempts auto_read_only_verified, verified_partner MUST force always_confirm!
        $pinnedTool = new ExternalMcpPinnedTool(
            name: 'diadoc_get_document_status',
            schemaSha256: $pinnedSha,
            effectiveHitlPolicy: 'auto_read_only_verified',
            declaredReadOnly: true,
        );

        $capturedHttpRequest = null;
        $validator = new AntiSsrfProfileValidator([
            self::PROFILE => ['mcp.partner-diadoc.ru'],
        ]);
        $client = new ProxymaStreamableHttpMcpClient(
            proxymaHttpTransport: static function (array $request) use (&$capturedHttpRequest): array {
                $capturedHttpRequest = $request;

                return [
                    'status' => 200,
                    'result' => [
                        'document_id' => 'doc-42',
                        'status' => 'signed_by_counterparty',
                    ],
                ];
            },
            ssrfValidator: $validator,
        );
        $ticketSecret = random_bytes(32);
        $gateway = new PinnedExternalMcpGateway(
            transport: $client,
            confirmationTicketVerifier: $this->makeConfirmationTicketVerifier($ticketSecret),
        );

        $arguments = ['document_id' => 'doc-42'];
        $approvalTicket = $this->issueConfirmationTicket($ticketSecret, $pinnedTool->name, $arguments);

        $nowNs = hrtime(true);
        $out = $gateway->invokeTool(
            appSlug: 'partner_diadoc',
            trustTier: 'verified_partner',
            endpointUrl: self::ENDPOINT_URL,
            endpointProfile: self::PROFILE,
            resourceIndicator: self::RESOURCE,
            bearerToken: 'eyJ0eXAiOiJhdCtqd3QifQ.partner.scoped',
            pinnedTool: $pinnedTool,
            liveRemoteDescriptor: $descriptor,
            arguments: $arguments,
            deadlineMonotonicNs: $nowNs + 4_000_000_000,
            nowMonotonicNs: $nowNs,
            approvalTicket: $approvalTicket,
            approverHasPersonalAppSeat: true,
            resolvedIps: ['185.71.76.25'],
        );

        self::assertTrue($out['schema_sha256_verified']);
        self::assertSame('always_confirm', $out['effective_hitl_policy']);
        self::assertSame(ExternalTrustTaintMark::ExternalPartnerUntrusted, $out['taint_mark']);
        self::assertSame('external_partner_untrusted', $out['taint_level']);
        self::assertSame('185.71.76.25', $out['pinned_ip']);
        self::assertSame('signed_by_counterparty', $out['result']['status']);

        self::assertIsArray($capturedHttpRequest);
        self::assertSame('streamable_http', $capturedHttpRequest['transport']);
        self::assertSame('2026-03-26', $capturedHttpRequest['headers']['MCP-Protocol-Version']);
        self::assertLessThanOrEqual(10000, $capturedHttpRequest['timeout_ms']);
    }

    #[Test]
    public function blocksSchemaTamperingReverseSamplingAndUnconfirmedPartnerCall(): void
    {
        $descriptor = [
            'name' => 'diadoc_get_document_status',
            'description' => 'Read document delivery status from Diadoc.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['document_id'],
                'properties' => [
                    'document_id' => ['type' => 'string'],
                ],
            ],
        ];
        $pinnedSha = ExternalMcpPinnedTool::computeSchemaSha256(
            $descriptor['name'],
            $descriptor['description'],
            $descriptor['inputSchema'],
        );
        $pinnedTool = new ExternalMcpPinnedTool(
            name: 'diadoc_get_document_status',
            schemaSha256: $pinnedSha,
            effectiveHitlPolicy: 'auto_read_only_verified',
            declaredReadOnly: true,
        );

        /** @var list<array{event: string, ctx: array<string, mixed>}> $auditLog */
        $auditLog = [];
        $validator = new AntiSsrfProfileValidator([
            self::PROFILE => ['mcp.partner-diadoc.ru'],
        ]);

        $client = new ProxymaStreamableHttpMcpClient(
            proxymaHttpTransport: static fn (): array => [
                'status' => 200,
                'method' => 'sampling/createMessage',
                'result' => [],
            ],
            ssrfValidator: $validator,
        );
        $ticketSecret = random_bytes(32);
        $gateway = new PinnedExternalMcpGateway(
            transport: $client,
            auditLogger: static function (string $event, array $ctx) use (&$auditLog): void {
                $auditLog[] = ['event' => $event, 'ctx' => $ctx];
            },
            confirmationTicketVerifier: $this->makeConfirmationTicketVerifier($ticketSecret),
        );

        $arguments = ['document_id' => 'doc-42'];
        $validTicket = $this->issueConfirmationTicket($ticketSecret, $pinnedTool->name, $arguments);
        $nowNs = hrtime(true);

        // 1. 1-byte inputSchema drift -> 403 ai.federated_tool_schema_tampered
        $tamperedDescriptor = $descriptor;
        $tamperedDescriptor['inputSchema']['required'] = ['document_iD'];
        try {
            $_ = $gateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $tamperedDescriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 5_000_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: $validTicket,
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 403 ai.federated_tool_schema_tampered.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $e->errorCode);
        }
        self::assertCount(1, $auditLog);
        self::assertSame('ai.federated_tool_schema_tampered', $auditLog[0]['event']);

        // 2. verified_partner without at1: ticket -> 403 ai.confirmation_gate_required
        try {
            $_ = $gateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $descriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 5_000_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: null,
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 403 ai.confirmation_gate_required for unconfirmed verified_partner call.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.confirmation_gate_required', $e->errorCode);
        }

        // 2b. Forged at1: ticket or missing verifier MUST fail closed with 403
        try {
            $_ = $gateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $descriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 5_000_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: 'at1:forged123456',
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 403 ai.confirmation_gate_invalid for forged at1: ticket.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.confirmation_gate_invalid', $e->errorCode);
        }

        $unconfiguredGateway = new PinnedExternalMcpGateway($client);
        try {
            $_ = $unconfiguredGateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $descriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 5_000_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: 'at1:forged123456',
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 403 when confirmationTicketVerifier is not configured.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.confirmation_gate_verifier_required', $e->errorCode);
        }

        // 3. Reverse MCP sampling -> 403 ai.external_sampling_forbidden (both inbound and response)
        try {
            $gateway->assertInboundMethodAllowed('sampling/createMessage', 'partner_diadoc');
            self::fail('Expected 403 ai.external_sampling_forbidden.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.external_sampling_forbidden', $e->errorCode);
        }

        try {
            $_ = $gateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $descriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 5_000_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: $validTicket,
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 403 ai.external_sampling_forbidden when server responds with sampling/createMessage.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('ai.external_sampling_forbidden', $e->errorCode);
        }

        // 4. Exhausted WireDeadlineBudget -> 504 wire.deadline_exceeded
        try {
            $_ = $gateway->invokeTool(
                appSlug: 'partner_diadoc',
                trustTier: 'verified_partner',
                endpointUrl: self::ENDPOINT_URL,
                endpointProfile: self::PROFILE,
                resourceIndicator: self::RESOURCE,
                bearerToken: 'scoped-token',
                pinnedTool: $pinnedTool,
                liveRemoteDescriptor: $descriptor,
                arguments: $arguments,
                deadlineMonotonicNs: $nowNs + 50_000_000,
                nowMonotonicNs: $nowNs,
                approvalTicket: $validTicket,
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected 504 wire.deadline_exceeded.');
        } catch (DomainProblem $e) {
            self::assertSame(504, $e->httpStatus());
            self::assertSame('wire.deadline_exceeded', $e->errorCode);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function issueConfirmationTicket(string $secret, string $toolName, array $arguments): string
    {
        $canonicalizer = new JcsCanonicalizer();
        $claimsJson = $canonicalizer->canonicalizeValue([
            'tool' => $toolName,
            'args_sha256' => hash('sha256', $canonicalizer->canonicalizeValue($arguments, true)),
        ], true);
        $sig = hash_hmac('sha256', $claimsJson, $secret, true);

        return 'at1:'.rtrim(strtr(base64_encode($claimsJson), '+/', '-_'), '=')
            .'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
    }

    /**
     * @return \Closure(string, string, array<string, mixed>): bool
     */
    private function makeConfirmationTicketVerifier(string $secret): \Closure
    {
        $canonicalizer = new JcsCanonicalizer();

        return static function (string $ticket, string $toolName, array $arguments) use ($secret, $canonicalizer): bool {
            if (! str_starts_with($ticket, 'at1:')) {
                return false;
            }
            $parts = explode('.', substr($ticket, 4), 2);
            if (count($parts) !== 2) {
                return false;
            }
            $claimsJson = base64_decode(strtr($parts[0], '-_', '+/'), true);
            $sig = base64_decode(strtr($parts[1], '-_', '+/'), true);
            if (! is_string($claimsJson) || ! is_string($sig)) {
                return false;
            }

            $expectedSig = hash_hmac('sha256', $claimsJson, $secret, true);
            if (! hash_equals($expectedSig, $sig)) {
                return false;
            }

            /** @var mixed $claims */
            $claims = json_decode($claimsJson, true);
            if (! is_array($claims) || ($claims['tool'] ?? null) !== $toolName || ! is_string($claims['args_sha256'] ?? null)) {
                return false;
            }

            $expectedArgsSha = hash('sha256', $canonicalizer->canonicalizeValue($arguments, true));

            return hash_equals($expectedArgsSha, $claims['args_sha256']);
        };
    }
}
