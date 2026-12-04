<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Documents;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Data\ReadBlobGrantRequest;
use Billium\Documents\Data\StoredBlob;
use Billium\Documents\Data\StoreRenderBlob;
use Billium\Documents\Data\TemporaryBlobGrant;
use Closure;
use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use FlexCrm\Modules\Billing\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;

final readonly class VaulterBillingDocumentStoreAdapter implements DocumentStorage
{
    /** @param Closure(string, string): WireContext $context */
    public function __construct(
        private DatabaseManager $databases,
        private CallerContext $callers,
        private ClockInterface $clock,
        private WireClient $wire,
        private Closure $context,
    ) {}

    public static function fromApplication(Application $app): self
    {
        $db = $app->make(DatabaseManager::class);
        $headers = new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $wire = new WireClient(new WireProtocol($headers, new MountedWireKeys(new FileSecrets('/run/secrets/central/wire'))),
            new CurlWireTransport(['files' => (string) $app['config']->get('saas_billing.files_origin', env('BILLING_FILES_WIRE_ORIGIN', ''))],
                curl_init(...), curl_exec(...)), $db->getConnections(...));

        return new self($db, $app->make(CallerContext::class), $app->make(ClockInterface::class), $wire,
            static function (string $seller, string $environment) use ($headers): WireContext {
                $name = self::scopeDigest($seller, $environment).'.json';
                $raw = (new FileSecrets('/run/secrets/central/billing/files'))->read($name);
                $json = (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
                $claims = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

                return WireContext::fromClaims($claims, $headers);
            });
    }

    public function store(StoreRenderBlob $command): StoredBlob
    {
        if ($command->contentType !== 'application/pdf' || !str_starts_with($command->bytes, '%PDF-')
            || !hash_equals('sha256:'.hash('sha256', $command->bytes), $command->outputDigest)) {
            throw new RuntimeException('Billing PDF bytes do not match the immutable render digest.');
        }
        $data = $this->call('store', $command->sellerRef, $command->environment, $command->uploadKey, [
            'content_type' => $command->contentType, 'bytes_base64' => base64_encode($command->bytes),
            'output_digest' => $command->outputDigest, 'retention_until' => $command->retentionPinnedUntil?->format('Y-m-d\TH:i:s.uP'),
        ]);
        if (($data->output_digest ?? null) !== $command->outputDigest || ($data->byte_size ?? null) !== strlen($command->bytes)
            || ($data->content_type ?? null) !== $command->contentType
            || preg_match('/\Avaulter:[^:]+:[^:]+:[^:]+\z/', (string) ($data->vaulter_ref ?? '')) !== 1) {
            throw new RuntimeException('Vaulter acknowledged a different render artifact.');
        }

        return new StoredBlob(self::reference($command->sellerRef, $command->environment, $command->uploadKey),
            $command->outputDigest, $command->contentType, strlen($command->bytes), ($data->replayed ?? false) === true);
    }

    public function issueReadGrant(ReadBlobGrantRequest $request): TemporaryBlobGrant
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $uploadKey = self::uploadKey($request->sellerRef, $request->environment, $request->blobRef);
        if ($request->ttlSeconds < 1 || $request->ttlSeconds > 300 || $request->actorRef !== $this->callers->current()->actorRef) {
            throw BillingProblems::admissionDenied('Billing blob grant requires the authenticated actor and a bounded TTL.');
        }
        $data = $this->call('read-grant', $request->sellerRef, $request->environment, $uploadKey,
            ['actor_ref' => $request->actorRef, 'ttl_seconds' => $request->ttlSeconds], mutation: false);
        $now = $this->clock->now();
        $url = $data->temporary_url ?? null;
        $expires = $data->expires_at ?? null;
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !is_string($expires)) {
            throw new RuntimeException('Vaulter did not return a scoped HTTPS read grant.');
        }
        $expiresAt = new DateTimeImmutable($expires);
        if ($expiresAt <= $now || $expiresAt > $now->modify('+'.$request->ttlSeconds.' seconds')) {
            throw new RuntimeException('Vaulter read grant expiry falls outside the requested lifetime.');
        }

        return new TemporaryBlobGrant($request->blobRef, $url, $expiresAt);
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
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        if ($caller->sellerRef !== $seller || $caller->environment !== $environment || !in_array($environment, ['test', 'live'], true)) {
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

        $scope = ['seller_ref' => $seller, 'environment' => $environment, 'upload_key' => $uploadKey];
        $operation = new WireOperation('files.billing.'.str_replace('-', '_', $action), 'POST', '/internal/v1/files/billing/'.$action, $mutation);
        $receipt = $this->wire->call($operation, $context, (string) Str::uuid7(),
            $mutation ? 'billing:'.hash('sha256', json_encode([$action, $scope], JSON_THROW_ON_ERROR)) : null,
            json_encode($scope + $body, JSON_THROW_ON_ERROR), class: WireDeadlineClass::Sensitive);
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
