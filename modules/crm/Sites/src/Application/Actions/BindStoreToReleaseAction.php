<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Database\ConnectionInterface;

/**
 * Internal step of PublishSiteAction that binds a tenant store, price channel,
 * fulfillment warehouse, and delivery/payment restrictions to a release candidate.
 *
 * Active releases are strictly read-only; no standalone PUT endpoint is exposed.
 * Rollback via ActivateSiteReleaseAction restores the previous release's binding.
 */
final readonly class BindStoreToReleaseAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private JcsCanonicalizer $jcs;

    public function __construct(?JcsCanonicalizer $jcs = null)
    {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * Validate and normalize a storeBinding payload before persistence.
     *
     * @param array<string, mixed> $raw
     * @return array{
     *   storeId: string,
     *   priceChannelId: string,
     *   fulfillmentRef: string,
     *   configuration: array<string, mixed>,
     *   bindingDigest: string
     * }
     */
    public function normalize(array $raw): array
    {
        $storeId = $raw['storeId'] ?? null;
        $priceChannelId = $raw['priceChannelId'] ?? null;
        $fulfillmentRef = $raw['fulfillmentRef'] ?? null;

        if (!is_string($storeId) || preg_match(self::UUID_PATTERN, $storeId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'Valid storeId UUID is required.');
        }
        if (!is_string($priceChannelId) || preg_match(self::UUID_PATTERN, $priceChannelId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'Valid priceChannelId UUID is required.');
        }
        if (!is_string($fulfillmentRef) || trim($fulfillmentRef) === '' || strlen(trim($fulfillmentRef)) > 128) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'Valid fulfillmentRef is required.');
        }

        $configuration = [];
        if (array_key_exists('deliveryMethods', $raw) && $raw['deliveryMethods'] !== null) {
            if (!is_array($raw['deliveryMethods']) || !array_is_list($raw['deliveryMethods'])) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'deliveryMethods must be a list.');
            }
            $methods = [];
            foreach ($raw['deliveryMethods'] as $method) {
                if (!is_string($method) || trim($method) === '') {
                    throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'Each delivery method must be a non-empty string.');
                }
                $methods[] = trim($method);
            }
            $configuration['deliveryMethods'] = array_values(array_unique($methods));
        }

        if (array_key_exists('paymentRestrictions', $raw) && $raw['paymentRestrictions'] !== null) {
            if (!is_array($raw['paymentRestrictions']) || array_is_list($raw['paymentRestrictions'])) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.store_binding_invalid', 'paymentRestrictions must be an object.');
            }
            $configuration['paymentRestrictions'] = $raw['paymentRestrictions'];
        }

        if (isset($raw['payerTypes']) && is_array($raw['payerTypes'])) {
            $configuration['payerTypes'] = array_values(array_unique(array_map('strval', $raw['payerTypes'])));
        }
        if (isset($raw['regions']) && is_array($raw['regions'])) {
            $configuration['regions'] = array_values(array_unique(array_map('strval', $raw['regions'])));
        }
        if (isset($raw['showOutOfStock'])) {
            $configuration['showOutOfStock'] = (bool) $raw['showOutOfStock'];
        }

        $normalized = [
            'storeId' => strtolower($storeId),
            'priceChannelId' => strtolower($priceChannelId),
            'fulfillmentRef' => trim($fulfillmentRef),
            'configuration' => $configuration,
        ];

        $digest = hash('sha256', $this->jcs->canonicalize(json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        return $normalized + ['bindingDigest' => $digest];
    }

    /**
     * Persist an immutable store binding for a candidate release.
     * Rejects if the release is already active (active releases are read-only).
     *
     * @param array<string, mixed> $rawBinding
     * @param (Closure(string, string, string, string): void)|null $storeVerifier
     * @return array{
     *   id: string,
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   fulfillmentRef: string,
     *   configuration: array<string, mixed>,
     *   bindingDigest: string
     * }
     */
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        string $siteId,
        string $releaseId,
        array $rawBinding,
        ?Closure $storeVerifier = null,
    ): array {
        $normalized = $this->normalize($rawBinding);

        if ($storeVerifier !== null) {
            $storeVerifier($companyId, $normalized['storeId'], $normalized['priceChannelId'], $normalized['fulfillmentRef']);
        }

        $site = $db->selectOne(
            'SELECT active_release_id AS "activeReleaseId" FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid',
            [$companyId, $siteId],
        );
        if ($site === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
        }

        if ($site->activeReleaseId !== null && strtolower((string) $site->activeReleaseId) === strtolower($releaseId)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'sites.active_release_readonly', 'Cannot modify store binding on an active release.');
        }

        $existing = $db->selectOne(
            'SELECT id FROM sites.store_bindings WHERE company_id = ?::uuid AND site_id = ?::uuid AND release_id = ?::uuid',
            [$companyId, $siteId, $releaseId],
        );
        if ($existing !== null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'sites.store_binding_immutable', 'Store binding for this release is already immutable.');
        }

        $configJson = $normalized['configuration'] === []
            ? '{}'
            : json_encode($normalized['configuration'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $row = $db->selectOne(
            'INSERT INTO sites.store_bindings (company_id, site_id, release_id, store_id, price_channel_id, fulfillment_ref, configuration)'
            .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::jsonb)'
            .' RETURNING id, site_id AS "siteId", release_id AS "releaseId", store_id AS "storeId",'
            .' price_channel_id AS "priceChannelId", fulfillment_ref AS "fulfillmentRef", configuration',
            [
                $companyId,
                $siteId,
                $releaseId,
                $normalized['storeId'],
                $normalized['priceChannelId'],
                $normalized['fulfillmentRef'],
                $configJson,
            ],
        );

        return [
            'id' => (string) $row->id,
            'siteId' => (string) $row->siteId,
            'releaseId' => (string) $row->releaseId,
            'storeId' => (string) $row->storeId,
            'priceChannelId' => (string) $row->priceChannelId,
            'fulfillmentRef' => (string) $row->fulfillmentRef,
            'configuration' => is_string($row->configuration)
                ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->configuration,
            'bindingDigest' => $normalized['bindingDigest'],
        ];
    }

    /**
     * Read the immutable store binding for a specific release.
     *
     * @return array{
     *   id: string,
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   fulfillmentRef: string,
     *   configuration: array<string, mixed>
     * }|null
     */
    public function findForRelease(ConnectionInterface $db, string $companyId, string $siteId, string $releaseId): ?array
    {
        $row = $db->selectOne(
            'SELECT id, site_id AS "siteId", release_id AS "releaseId", store_id AS "storeId",'
            .' price_channel_id AS "priceChannelId", fulfillment_ref AS "fulfillmentRef", configuration'
            .' FROM sites.store_bindings'
            .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND release_id = ?::uuid',
            [$companyId, $siteId, $releaseId],
        );
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id,
            'siteId' => (string) $row->siteId,
            'releaseId' => (string) $row->releaseId,
            'storeId' => (string) $row->storeId,
            'priceChannelId' => (string) $row->priceChannelId,
            'fulfillmentRef' => (string) $row->fulfillmentRef,
            'configuration' => is_string($row->configuration)
                ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->configuration,
        ];
    }

    /**
     * Read the store binding of the currently active release of a site.
     *
     * @return array{
     *   id: string,
     *   siteId: string,
     *   releaseId: string,
     *   storeId: string,
     *   priceChannelId: string,
     *   fulfillmentRef: string,
     *   configuration: array<string, mixed>
     * }|null
     */
    public function findForActiveRelease(ConnectionInterface $db, string $companyId, string $siteId): ?array
    {
        $row = $db->selectOne(
            'SELECT b.id, b.site_id AS "siteId", b.release_id AS "releaseId", b.store_id AS "storeId",'
            .' b.price_channel_id AS "priceChannelId", b.fulfillment_ref AS "fulfillmentRef", b.configuration'
            .' FROM sites.sites s'
            .' JOIN sites.store_bindings b'
            .'   ON b.company_id = s.company_id AND b.site_id = s.id AND b.release_id = s.active_release_id'
            .' WHERE s.company_id = ?::uuid AND s.id = ?::uuid AND s.active_release_id IS NOT NULL',
            [$companyId, $siteId],
        );
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id,
            'siteId' => (string) $row->siteId,
            'releaseId' => (string) $row->releaseId,
            'storeId' => (string) $row->storeId,
            'priceChannelId' => (string) $row->priceChannelId,
            'fulfillmentRef' => (string) $row->fulfillmentRef,
            'configuration' => is_string($row->configuration)
                ? (array) json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->configuration,
        ];
    }
}
