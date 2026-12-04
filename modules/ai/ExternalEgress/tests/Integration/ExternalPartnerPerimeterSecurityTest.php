<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Integration;

use BadMethodCallException;
use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\ExternalEgress\Application\Services\PinnedExternalMcpGateway;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalMcpPinnedTool;
use FlexCrm\Modules\ExternalEgress\Domain\ValueObjects\ExternalTrustTaintMark;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Http\ProxymaStreamableHttpMcpClient;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Security\AntiSsrfProfileValidator;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalPayloadFlsProjector;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\ProxymaPartnerWebhookDispatcher;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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
    '/modules/crm/Access/src/Contracts/FieldPolicyMode.php',
    '/modules/crm/Access/src/Contracts/SearchFieldGuard.php',
    '/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php',
    '/modules/crm/Access/src/Infrastructure/Fls/AntiOracleQueryAstGuard.php',
    '/modules/crm/Access/src/Infrastructure/Fls/FieldPolicyEnforcer.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Application/Services/ExternalAppSecurityPolicyEvaluator.php',
    '/modules/crm/VerticalHost/src/Application/Services/ExternalPayloadFlsProjector.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/StandardWebhooksSigner.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/ProxymaPartnerWebhookDispatcher.php',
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

final class ExternalPartnerPerimeterSecurityTest extends TestCase
{
    private const string PROFILE = 'partner_diadoc_profile';

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function blockedSsrfDestinations(): iterable
    {
        yield 'ipv4_loopback' => ['https://127.0.0.1/webhook', ['127.0.0.1']];
        yield 'ipv4_metadata' => ['https://169.254.169.254/latest/meta-data', ['169.254.169.254']];
        yield 'ipv4_rfc1918_10' => ['https://10.0.0.5/mcp', ['10.0.0.5']];
        yield 'ipv4_rfc1918_172' => ['https://172.16.10.5/mcp', ['172.16.10.5']];
        yield 'ipv4_rfc1918_192' => ['https://192.168.1.1/mcp', ['192.168.1.1']];
        yield 'ipv6_loopback' => ['https://[::1]/mcp', ['::1']];
        yield 'ipv6_ula' => ['https://[fc00::1]/mcp', ['fc00::1']];
        yield 'ipv6_link_local' => ['https://[fe80::1]/mcp', ['fe80::1']];
        yield 'ipv6_mapped_v4_loopback' => ['https://[::ffff:127.0.0.1]/mcp', ['::ffff:127.0.0.1']];
        yield 'dns_rebinding_to_private' => ['https://mcp.partner-diadoc.ru/mcp', ['10.0.0.5']];
        yield 'empty_resolved_ips_no_dns' => ['https://mcp.partner-diadoc.ru/mcp', []];
        yield 'non_allowlisted_host' => ['https://evil.attacker.example/mcp', ['1.1.1.1']];
        yield 'plain_http_rejected' => ['http://mcp.partner-diadoc.ru/mcp', ['1.1.1.1']];
        yield 'non_443_port_rejected' => ['https://mcp.partner-diadoc.ru:8443/mcp', ['1.1.1.1']];
    }

    /**
     * @param list<string> $resolvedIps
     */
    #[Test]
    #[DataProvider('blockedSsrfDestinations')]
    public function blocksSsrfPrivateIpAndNonAllowlistedHost(string $url, array $resolvedIps): void
    {
        $validator = new AntiSsrfProfileValidator([
            self::PROFILE => ['mcp.partner-diadoc.ru', 'webhooks.partner-diadoc.ru'],
        ]);

        try {
            $_ = $validator->validate($url, self::PROFILE, $resolvedIps);
            self::fail(sprintf('Expected AntiSsrfProfileValidator to block "%s".', $url));
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertContains($e->errorCode, [
                'egress.ssrf_blocked',
                'egress.host_not_allowlisted',
                'egress.https_required',
                'egress.invalid_destination_url',
            ]);
        }

        // Verify ProxymaPartnerWebhookDispatcher also enforces identical SSRF & allowlist blocks
        $enforcer = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $dispatcher = new ProxymaPartnerWebhookDispatcher(
            proxymaTransport: static fn (): array => ['status' => 200],
            flsProjector: new ExternalPayloadFlsProjector($enforcer),
        );

        try {
            $_ = $dispatcher->validateDestination($url, ['mcp.partner-diadoc.ru', 'webhooks.partner-diadoc.ru'], $resolvedIps);
            self::fail(sprintf('Expected ProxymaPartnerWebhookDispatcher to block "%s".', $url));
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
        }
    }

    #[Test]
    public function failsClosedOnEmptyDnsResolutionAndPinsPublicDnsResult(): void
    {
        $emptyValidator = new AntiSsrfProfileValidator(
            profileHostAllowlists: [self::PROFILE => ['mcp.partner-diadoc.ru']],
            dnsResolver: static fn (): array => [],
        );
        try {
            $_ = $emptyValidator->validate('https://mcp.partner-diadoc.ru/mcp', self::PROFILE);
            self::fail('Expected 403 egress.ssrf_blocked on empty DNS resolution.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('egress.ssrf_blocked', $e->errorCode);
        }

        $enforcer = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $emptyDispatcher = new ProxymaPartnerWebhookDispatcher(
            proxymaTransport: static fn (): array => ['status' => 200],
            flsProjector: new ExternalPayloadFlsProjector($enforcer),
            dnsResolver: static fn (): array => [],
        );
        try {
            $_ = $emptyDispatcher->validateDestination('https://webhooks.partner-diadoc.ru/crm', ['webhooks.partner-diadoc.ru']);
            self::fail('Expected 403 webhook.ssrf_blocked on empty DNS resolution.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('webhook.ssrf_blocked', $e->errorCode);
        }

        $publicValidator = new AntiSsrfProfileValidator(
            profileHostAllowlists: [self::PROFILE => ['mcp.partner-diadoc.ru']],
            dnsResolver: static fn (): array => ['185.71.76.25'],
        );
        $validated = $publicValidator->validate('https://mcp.partner-diadoc.ru/mcp', self::PROFILE);
        self::assertSame('185.71.76.25', $validated['pinned_ip']);

        $publicDispatcher = new ProxymaPartnerWebhookDispatcher(
            proxymaTransport: static fn (): array => ['status' => 200],
            flsProjector: new ExternalPayloadFlsProjector($enforcer),
            dnsResolver: static fn (): array => ['185.71.76.10'],
        );
        $webhookValidated = $publicDispatcher->validateDestination('https://webhooks.partner-diadoc.ru/crm', ['webhooks.partner-diadoc.ru']);
        self::assertSame('185.71.76.10', $webhookValidated['pinned_ip']);
    }

    #[Test]
    public function enforcesS04NoExternalIoInsideOpenTransactionAndFullPerimeterFlow(): void
    {
        $validator = new AntiSsrfProfileValidator([
            self::PROFILE => ['mcp.partner-diadoc.ru'],
        ]);

        $inTxConnection = new class implements ConnectionInterface
        {
            private int $level = 1;

            public function transactionLevel(): int
            {
                return $this->level;
            }

            public function table($table, $as = null)
            {
                throw new BadMethodCallException();
            }

            public function raw($value)
            {
                throw new BadMethodCallException();
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return 0;
            }

            public function unprepared($query): bool
            {
                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void
            {
                ++$this->level;
            }

            public function commit(): void
            {
                --$this->level;
            }

            public function rollBack($toLevel = null): void
            {
                $this->level = 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };

        $txClient = new ProxymaStreamableHttpMcpClient(
            proxymaHttpTransport: static fn (): array => ['status' => 200, 'result' => []],
            ssrfValidator: $validator,
            db: $inTxConnection,
        );

        try {
            $_ = $txClient->callTool(
                endpointUrl: 'https://mcp.partner-diadoc.ru/mcp',
                endpointProfile: self::PROFILE,
                resourceIndicator: 'https://mcp.partner-diadoc.ru/mcp',
                bearerToken: 'token',
                toolName: 'diadoc_get_document_status',
                arguments: ['document_id' => '1'],
                timeoutMs: 2000,
                resolvedIps: ['185.71.76.25'],
            );
            self::fail('Expected S04 error when calling external MCP inside an open DB transaction.');
        } catch (DomainProblem $e) {
            self::assertSame(500, $e->httpStatus());
            self::assertSame('external_egress.io_inside_tx_forbidden', $e->errorCode);
        }

        // Verify clean Tx0 MCP call tags result ExternalPartnerUntrusted
        $cleanClient = new ProxymaStreamableHttpMcpClient(
            proxymaHttpTransport: static fn (): array => [
                'status' => 200,
                'result' => ['ok' => true],
            ],
            ssrfValidator: $validator,
        );
        $ticketSecret = random_bytes(32);
        $canonicalizer = new JcsCanonicalizer();
        $gateway = new PinnedExternalMcpGateway(
            transport: $cleanClient,
            confirmationTicketVerifier: static function (string $ticket, string $toolName, array $arguments) use ($ticketSecret, $canonicalizer): bool {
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
                if (! hash_equals(hash_hmac('sha256', $claimsJson, $ticketSecret, true), $sig)) {
                    return false;
                }
                /** @var mixed $claims */
                $claims = json_decode($claimsJson, true);

                return is_array($claims)
                    && ($claims['tool'] ?? null) === $toolName
                    && is_string($claims['args_sha256'] ?? null)
                    && hash_equals(hash('sha256', $canonicalizer->canonicalizeValue($arguments, true)), $claims['args_sha256']);
            },
        );
        $descriptor = [
            'name' => 'diadoc_get_document_status',
            'description' => 'Read status',
            'inputSchema' => ['type' => 'object'],
        ];
        $pinnedTool = new ExternalMcpPinnedTool(
            name: 'diadoc_get_document_status',
            schemaSha256: ExternalMcpPinnedTool::computeSchemaSha256(
                $descriptor['name'],
                $descriptor['description'],
                $descriptor['inputSchema'],
            ),
            effectiveHitlPolicy: 'always_confirm',
        );
        $claimsJson = $canonicalizer->canonicalizeValue([
            'tool' => $pinnedTool->name,
            'args_sha256' => hash('sha256', $canonicalizer->canonicalizeValue([], true)),
        ], true);
        $sig = hash_hmac('sha256', $claimsJson, $ticketSecret, true);
        $signedTicket = 'at1:'.rtrim(strtr(base64_encode($claimsJson), '+/', '-_'), '=')
            .'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

        $nowNs = hrtime(true);
        $res = $gateway->invokeTool(
            appSlug: 'partner_diadoc',
            trustTier: 'verified_partner',
            endpointUrl: 'https://mcp.partner-diadoc.ru/mcp',
            endpointProfile: self::PROFILE,
            resourceIndicator: 'https://mcp.partner-diadoc.ru/mcp',
            bearerToken: 'scoped-token',
            pinnedTool: $pinnedTool,
            liveRemoteDescriptor: $descriptor,
            arguments: [],
            deadlineMonotonicNs: $nowNs + 3_000_000_000,
            nowMonotonicNs: $nowNs,
            approvalTicket: $signedTicket,
            resolvedIps: ['185.71.76.25'],
        );

        self::assertSame(ExternalTrustTaintMark::ExternalPartnerUntrusted, $res['taint_mark']);
        self::assertSame('185.71.76.25', $res['pinned_ip']);
    }
}
