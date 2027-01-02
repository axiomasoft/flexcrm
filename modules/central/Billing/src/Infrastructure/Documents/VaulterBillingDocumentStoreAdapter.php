<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Documents;

use Billium\Laravel\Host\Driver;
use Billium\Laravel\Wire\JsonObject;
use Closure;
use DateTimeImmutable;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Wire\MountedWireKeys;
use Flex\Wire\Client\CurlWireTransport;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireDeadlineClass;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireOperation;
use Flex\Wire\WireOutcome;
use Flex\Wire\WireProtocol;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;

/**
 * Host SPI driver (`document.store`, `document.readGrant`, `document.deleteOrphan`)
 * storing immutable rendered PDFs and callback custody payloads in Vaulter (`files` cell).
 */
final readonly class VaulterBillingDocumentStoreAdapter implements Driver
{
    /** @param Closure(string, string): WireContext $context */
    public function __construct(
        private DatabaseManager $databases,
        private BillingScopeContext $scopes,
        private ClockInterface $clock,
        private WireClient $wire,
        private Closure $context,
    ) {}

    public static function fromApplication(Application $app): self
    {
        $db = $app->make(DatabaseManager::class);
        $headers = new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $wire = new WireClient(
            new WireProtocol($headers, new MountedWireKeys(new FileSecrets('/run/secrets/central/wire'))),
            new CurlWireTransport(
                ['files' => (string) $app['config']->get('saas_billing.files_origin', env('BILLING_FILES_WIRE_ORIGIN', ''))],
                curl_init(...),
                curl_exec(...),
            ),
            $db->getConnections(...),
        );

        return new self(
            $db,
            $app->make(BillingScopeContext::class),
            $app->make(ClockInterface::class),
            $wire,
            static function (string $seller, string $environment) use ($headers): WireContext {
                $name = self::scopeDigest($seller, $environment).'.json';
                $raw = (new FileSecrets('/run/secrets/central/billing/files'))->read($name);
                $json = (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
                $claims = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

                return WireContext::fromClaims($claims, $headers);
            },
        );
    }

    public function invoke(string $operation, JsonObject $input, ?string $idempotencyKey): stdClass|string|null
    {
        $payload = json_decode(json_encode($input->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid document storage SPI payload.');
        }

        return match ($operation) {
            'document.store' => (object) $this->store($payload),
            'document.readGrant' => (object) $this->issueReadGrant($payload),
            'document.deleteOrphan' => (object) ['deleted' => $this->deleteOrphan(
                (string) $payload['sellerRef'],
                (string) $payload['environment'],
                (string) $payload['blobRef'],
            )],
            default => throw new InvalidArgumentException("Unsupported document storage SPI operation: {$operation}"),
        };
    }

    /**
     * @param array<string, mixed> $command
     * @return array{blobRef: string, outputDigest: string, contentType: string, byteSize: int, replayed: bool}
     */
    public function store(array $command): array
    {
        $bytes = isset($command['bytesBase64']) && is_string($command['bytesBase64'])
            ? base64_decode($command['bytesBase64'], true)
            : (isset($command['bytes']) && is_string($command['bytes']) ? $command['bytes'] : false);
        $contentType = (string) ($command['contentType'] ?? '');
        $outputDigest = (string) ($command['outputDigest'] ?? '');
        if ($bytes === false || $contentType !== 'application/pdf' || !str_starts_with($bytes, '%PDF-')
            || !hash_equals('sha256:'.hash('sha256', $bytes), $outputDigest)) {
            throw new RuntimeException('Billing PDF bytes do not match the immutable render digest.');
        }
        $sellerRef = (string) $command['sellerRef'];
        $environment = (string) $command['environment'];
        $uploadKey = (string) $command['uploadKey'];
        $retention = isset($command['retentionPinnedUntil']) && is_string($command['retentionPinnedUntil'])
            ? (new DateTimeImmutable($command['retentionPinnedUntil']))->format('Y-m-d\TH:i:s.uP')
            : null;
        $data = $this->call('store', $sellerRef, $environment, $uploadKey, [
            'content_type' => $contentType,
            'bytes_base64' => base64_encode($bytes),
            'output_digest' => $outputDigest,
            'retention_until' => $retention,
        ]);
        if (($data->output_digest ?? null) !== $outputDigest || ($data->byte_size ?? null) !== strlen($bytes)
            || ($data->content_type ?? null) !== $contentType
            || preg_match('/\Avaulter:[^:]+:[^:]+:[^:]+\z/', (string) ($data->vaulter_ref ?? '')) !== 1) {
            throw new RuntimeException('Vaulter acknowledged a different render artifact.');
        }

        return [
            'blobRef' => self::reference($sellerRef, $environment, $uploadKey),
            'outputDigest' => $outputDigest,
            'contentType' => $contentType,
            'byteSize' => strlen($bytes),
            'replayed' => ($data->replayed ?? false) === true,
        ];
    }

    /**
     * @param array<string, mixed> $request
     * @return array{blobRef: string, temporaryUrl: string, expiresAt: string}
     */
    public function issueReadGrant(array $request): array
    {
        BillingScope::assertRoot($this->databases);
        $sellerRef = (string) $request['sellerRef'];
        $environment = (string) $request['environment'];
        $blobRef = (string) $request['blobRef'];
        $ttlSeconds = (int) ($request['ttlSeconds'] ?? 0);
        $actorRef = (string) ($request['actorRef'] ?? '');
        $uploadKey = self::uploadKey($sellerRef, $environment, $blobRef);
        if ($ttlSeconds < 1 || $ttlSeconds > 300 || $actorRef !== $this->scopes->current()->actorRef) {
            throw BillingProblems::admissionDenied('Billing blob grant requires the authenticated actor and a bounded TTL.');
        }
        $data = $this->call(
            'read-grant',
            $sellerRef,
            $environment,
            $uploadKey,
            ['actor_ref' => $actorRef, 'ttl_seconds' => $ttlSeconds],
            mutation: false,
        );
        $now = $this->clock->now();
        $url = $data->temporary_url ?? null;
        $expires = $data->expires_at ?? null;
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !is_string($expires)) {
            throw new RuntimeException('Vaulter did not return a scoped HTTPS read grant.');
        }
        $expiresAt = new DateTimeImmutable($expires);
        if ($expiresAt <= $now || $expiresAt > $now->modify('+'.$ttlSeconds.' seconds')) {
            throw new RuntimeException('Vaulter read grant expiry falls outside the requested lifetime.');
        }

        return [
            'blobRef' => $blobRef,
            'temporaryUrl' => $url,
            'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    public function deleteOrphan(string $sellerRef, string $environment, string $blobRef): bool
    {
        $uploadKey = self::uploadKey($sellerRef, $environment, $blobRef);
        $data = $this->call('delete-orphan', $sellerRef, $environment, $uploadKey, []);

        return in_array($data->status ?? null, ['deleted', 'absent'], true);
    }

    /** @param array<string, mixed> $body */
    public function call(string $action, string $seller, string $environment, string $uploadKey, array $body, bool $mutation = true): stdClass
    {
        BillingScope::assertRoot($this->databases);
        $scope = $this->scopes->current();
        if ($scope->sellerRef !== $seller || $scope->environment !== $environment || !in_array($environment, ['test', 'live'], true)) {
            throw BillingProblems::admissionDenied('Files billing scope is outside the authenticated seller grants.');
        }
        if (preg_match('/\A[A-Za-z0-9:_-]{1,128}\z/', $uploadKey) !== 1
            || !in_array($action, ['store', 'read-grant', 'delete-orphan', 'render', 'archive-callback', 'read-callback'], true)) {
            throw new RuntimeException('Unsupported billing Wire operation or upload key.');
        }
        $context = ($this->context)($seller, $environment);
        if ($context->issuerCell !== 'central' || $context->audienceCell !== 'files') {
            throw BillingProblems::admissionDenied('Billing storage requires a central-to-files Wire context.');
        }

        $wireScope = ['seller_ref' => $seller, 'environment' => $environment, 'upload_key' => $uploadKey];
        $operation = new WireOperation('files.billing.'.str_replace('-', '_', $action), 'POST', '/internal/v1/files/billing/'.$action, $mutation);
        $receipt = $this->wire->call(
            $operation,
            $context,
            (string) Str::uuid7(),
            $mutation ? 'billing:'.hash('sha256', json_encode([$action, $wireScope], JSON_THROW_ON_ERROR)) : null,
            json_encode($wireScope + $body, JSON_THROW_ON_ERROR),
            class: WireDeadlineClass::Sensitive,
        );
        $result = $receipt->result;
        $data = $result->data;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || !$data instanceof stdClass
            || ($data->seller_ref ?? null) !== $seller || ($data->environment ?? null) !== $environment
            || ($data->upload_key ?? null) !== $uploadKey) {
            throw new RuntimeException('Files did not confirm the requested billing upload scope.');
        }

        $data->replayed = $receipt->replayed;

        return $data;
    }

    private static function reference(string $seller, string $environment, string $uploadKey): string
    {
        return 'billing-vault:'.self::scopeDigest($seller, $environment).':'.$uploadKey;
    }

    private static function uploadKey(string $seller, string $environment, string $reference): string
    {
        $prefix = self::reference($seller, $environment, '');
        if (!str_starts_with($reference, $prefix)) {
            throw BillingProblems::admissionDenied('Billing blob belongs to a different seller or environment.');
        }

        return substr($reference, strlen($prefix));
    }

    private static function scopeDigest(string $seller, string $environment): string
    {
        return hash('sha256', json_encode([$seller, $environment], JSON_THROW_ON_ERROR));
    }
}
