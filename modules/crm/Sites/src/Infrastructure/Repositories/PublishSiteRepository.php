<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final readonly class PublishSiteRepository
{
    private const string HOSTNAME_PATTERN = '/\A[a-z0-9][a-z0-9.-]{1,252}\z/';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array ALLOWED_PUBLIC_BLOCK_TYPES = [
        'hero',
        'text',
        'image',
        'gallery',
        'cta',
        'columns',
        'spacer',
        'nav',
        'footer',
    ];

    /** @var ConnectionInterface|Closure(): ConnectionInterface */
    private ConnectionInterface|Closure $db;
    private JcsCanonicalizer $jcs;

    /** @param ConnectionInterface|Closure(): ConnectionInterface $db */
    public function __construct(ConnectionInterface|Closure $db, ?JcsCanonicalizer $jcs = null)
    {
        $this->db = $db;
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * Bind a verified domain claim to a site.
     *
     * @param array<string, array{
     *   tenantBinding: string,
     *   companyId: string,
     *   siteId: string,
     *   domainClaimId: string
     * }> $trustedDomains
     * @return array{siteId: string, hostname: string, domainClaimId: string, proofRef: string, version: int}
     */
    public function bindDomain(
        string $companyId,
        string $siteId,
        string $hostname,
        string $proofRef,
        ?int $expectedVersion,
        array $trustedDomains,
        ?ConnectionInterface $db = null,
    ): array {
        $normalizedHost = strtolower(trim($hostname));
        if (preg_match(self::HOSTNAME_PATTERN, $normalizedHost) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.hostname_invalid', 'Invalid hostname.');
        }
        if (trim($proofRef) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.domain_proof_required', 'Domain proofRef is required.');
        }

        $claim = $trustedDomains[$normalizedHost] ?? null;
        if (!is_array($claim)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'sites.domain_claim_unverified', 'No verified ingress claim exists for this hostname.');
        }

        if (strtolower((string) ($claim['companyId'] ?? '')) !== strtolower($companyId)
            || strtolower((string) ($claim['siteId'] ?? '')) !== strtolower($siteId)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'sites.domain_claim_conflict', 'Hostname claim is bound to a different site or company.');
        }

        $domainClaimId = strtolower((string) ($claim['domainClaimId'] ?? ''));
        if (preg_match(self::UUID_PATTERN, $domainClaimId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.domain_claim_invalid', 'Invalid domainClaimId in trusted claim.');
        }

        $conn = $this->connection($db);

        return $conn->transaction(static function () use ($conn, $companyId, $siteId, $normalizedHost, $domainClaimId, $proofRef, $expectedVersion): array {
            $site = $conn->selectOne(
                'SELECT id, hostname, domain_claim_id AS "domainClaimId", version FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $siteId],
            );
            if ($site === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
            }

            $currentVersion = (int) $site->version;
            if ($expectedVersion !== null && $currentVersion !== $expectedVersion) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Site version conflict during domain bind.');
            }

            // Ensure no other site in the same company holds this domain_claim_id
            $competing = $conn->selectOne(
                'SELECT id FROM sites.sites WHERE company_id = ?::uuid AND domain_claim_id = ?::uuid AND id <> ?::uuid',
                [$companyId, $domainClaimId, $siteId],
            );
            if ($competing !== null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.domain_claim_conflict', 'Domain claim is already bound to another site.');
            }

            $updated = $conn->update(
                'UPDATE sites.sites SET hostname = ?, domain_claim_id = ?::uuid, version = version + 1, updated_at = pg_catalog.clock_timestamp()'
                .' WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?',
                [$normalizedHost, $domainClaimId, $companyId, $siteId, $currentVersion],
            );
            if ($updated !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Site version conflict during domain bind.');
            }

            return [
                'siteId' => $siteId,
                'hostname' => $normalizedHost,
                'domainClaimId' => $domainClaimId,
                'proofRef' => $proofRef,
                'version' => $currentVersion + 1,
            ];
        });
    }

    /**
     * Preview a release candidate without mutating state.
     *
     * @return array{
     *   siteId: string,
     *   baseVersion: int,
     *   activeReleaseId: ?string,
     *   manifestDigest: string,
     *   addedPaths: list<string>,
     *   changedPaths: list<string>,
     *   removedPaths: list<string>,
     *   mediaRefs: list<array{nodeId: string, revisionId: string}>,
     *   pageCount: int
     * }
     */
    public function previewRelease(
        string $companyId,
        PublishSiteInput $input,
        ?ConnectionInterface $db = null,
    ): array {
        $conn = $this->connection($db);

        $site = $conn->selectOne(
            'SELECT id, version, active_release_id AS "activeReleaseId", domain_claim_id AS "domainClaimId"'
            .' FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid',
            [$companyId, $input->siteId],
        );
        if ($site === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
        }

        $resolved = $this->loadAndValidatePageVersions($conn, $companyId, $input);
        $manifestDigest = $this->computeManifestDigest($input->siteId, $resolved['manifestEntries']);

        $currentPaths = [];
        $activeReleaseId = $site->activeReleaseId !== null ? (string) $site->activeReleaseId : null;
        if ($activeReleaseId !== null) {
            $rows = $conn->select(
                'SELECT path, page_id AS "pageId", revision_no AS "revisionNo"'
                .' FROM sites.release_pages WHERE company_id = ?::uuid AND site_id = ?::uuid AND release_id = ?::uuid',
                [$companyId, $input->siteId, $activeReleaseId],
            );
            foreach ($rows as $row) {
                $currentPaths[(string) $row->path] = ((string) $row->pageId).':'.((int) $row->revisionNo);
            }
        }

        $added = [];
        $changed = [];
        $nextPaths = [];
        foreach ($input->pageRevisions as $entry) {
            $sig = $entry['pageId'].':'.$entry['revisionNo'];
            $nextPaths[$entry['path']] = $sig;
            if (!isset($currentPaths[$entry['path']])) {
                $added[] = $entry['path'];
            } elseif ($currentPaths[$entry['path']] !== $sig) {
                $changed[] = $entry['path'];
            }
        }

        $removed = [];
        foreach (array_keys($currentPaths) as $oldPath) {
            if (!isset($nextPaths[$oldPath])) {
                $removed[] = $oldPath;
            }
        }

        sort($added);
        sort($changed);
        sort($removed);

        return [
            'siteId' => $input->siteId,
            'baseVersion' => (int) $site->version,
            'activeReleaseId' => $activeReleaseId,
            'manifestDigest' => $manifestDigest,
            'addedPaths' => $added,
            'changedPaths' => $changed,
            'removedPaths' => $removed,
            'mediaRefs' => $resolved['mediaRefs'],
            'pageCount' => count($input->pageRevisions),
        ];
    }

    /**
     * Persist durable publish intent (release candidate + release_pages) before any remote media I/O (S04/S05).
     *
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   expectedVersion: int,
     *   manifestDigest: string,
     *   status: string,
     *   statusUrl: string,
     *   mediaRefs: list<array{nodeId: string, revisionId: string}>
     * }
     */
    public function recordPublishIntent(
        string $companyId,
        string $actorId,
        PublishSiteInput $input,
        string $operationId,
        ?ConnectionInterface $db = null,
    ): array {
        if (!$input->confirmed) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.publish_confirmation_required', 'Publish must be explicitly confirmed.');
        }

        $conn = $this->connection($db);

        return $conn->transaction(function () use ($conn, $companyId, $actorId, $input, $operationId): array {
            $site = $conn->selectOne(
                'SELECT id, version, domain_claim_id AS "domainClaimId", active_release_id AS "activeReleaseId"'
                .' FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $input->siteId],
            );
            if ($site === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
            }
            if ($site->domainClaimId === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.domain_not_verified', 'Site requires a verified domain claim before publishing.');
            }

            $resolved = $this->loadAndValidatePageVersions($conn, $companyId, $input);
            $manifestDigest = $this->computeManifestDigest($input->siteId, $resolved['manifestEntries']);

            // Replay check by (company_id, operation_id)
            $existing = $conn->selectOne(
                'SELECT id, release_no AS "releaseNo", encode(manifest_digest, \'hex\') AS "manifestDigest", published_at AS "publishedAt"'
                .' FROM sites.releases WHERE company_id = ?::uuid AND site_id = ?::uuid AND operation_id = ?::uuid',
                [$companyId, $input->siteId, $operationId],
            );
            if ($existing !== null) {
                if (strtolower((string) $existing->manifestDigest) !== $manifestDigest) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'sites.operation_conflict', 'Operation ID already used for a different release manifest.');
                }

                return [
                    'operationId' => $operationId,
                    'siteId' => $input->siteId,
                    'releaseId' => (string) $existing->id,
                    'releaseNo' => (int) $existing->releaseNo,
                    'expectedVersion' => $input->expectedVersion,
                    'manifestDigest' => $manifestDigest,
                    'status' => $existing->publishedAt !== null ? 'succeeded' : 'queued',
                    'statusUrl' => sprintf('/api/v1/sites/%s/release-operations/%s', $input->siteId, $operationId),
                    'mediaRefs' => $resolved['mediaRefs'],
                ];
            }

            if ((int) $site->version !== $input->expectedVersion) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Site version conflict: another release changed the site.');
            }

            $nextReleaseNo = (int) ($conn->scalar(
                'SELECT COALESCE(MAX(release_no), 0) + 1 FROM sites.releases WHERE company_id = ?::uuid AND site_id = ?::uuid',
                [$companyId, $input->siteId],
            ) ?? 1);

            $releaseId = (string) Str::uuid7();
            $conn->insert(
                'INSERT INTO sites.releases (company_id, id, site_id, release_no, manifest_digest, author_id, published_at, operation_id)'
                ." VALUES (?::uuid, ?::uuid, ?::uuid, ?, decode(?, 'hex'), ?::uuid, NULL, ?::uuid)",
                [$companyId, $releaseId, $input->siteId, $nextReleaseNo, $manifestDigest, $actorId, $operationId],
            );

            foreach ($input->pageRevisions as $entry) {
                $conn->insert(
                    'INSERT INTO sites.release_pages (company_id, id, site_id, release_id, path, page_id, revision_no)'
                    .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?)',
                    [$companyId, (string) Str::uuid7(), $input->siteId, $releaseId, $entry['path'], $entry['pageId'], $entry['revisionNo']],
                );
            }

            return [
                'operationId' => $operationId,
                'siteId' => $input->siteId,
                'releaseId' => $releaseId,
                'releaseNo' => $nextReleaseNo,
                'expectedVersion' => $input->expectedVersion,
                'manifestDigest' => $manifestDigest,
                'status' => 'queued',
                'statusUrl' => sprintf('/api/v1/sites/%s/release-operations/%s', $input->siteId, $operationId),
                'mediaRefs' => $resolved['mediaRefs'],
            ];
        });
    }

    /**
     * Atomically switch active_release_id via CAS and emit SiteReleaseChanged outbox event in one commit.
     *
     * @param (Closure(ConnectionInterface, array<string, mixed>): void)|null $outboxWriter
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   previousReleaseId: ?string,
     *   version: int,
     *   status: string,
     *   manifestDigest: string
     * }
     */
    public function commitReleaseSwitch(
        string $companyId,
        string $siteId,
        string $releaseId,
        string $operationId,
        int $expectedVersion,
        ?Closure $outboxWriter = null,
        ?ConnectionInterface $db = null,
    ): array {
        $conn = $this->connection($db);

        return $conn->transaction(static function () use ($conn, $companyId, $siteId, $releaseId, $operationId, $expectedVersion, $outboxWriter): array {
            $site = $conn->selectOne(
                'SELECT id, hostname, version, domain_claim_id AS "domainClaimId", active_release_id AS "activeReleaseId"'
                .' FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $siteId],
            );
            if ($site === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
            }
            if ($site->domainClaimId === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.domain_not_verified', 'Site domain claim is missing.');
            }

            $release = $conn->selectOne(
                'SELECT id, release_no AS "releaseNo", encode(manifest_digest, \'hex\') AS "manifestDigest", published_at AS "publishedAt"'
                .' FROM sites.releases WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid AND operation_id = ?::uuid',
                [$companyId, $siteId, $releaseId, $operationId],
            );
            if ($release === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.release_not_found', 'Release candidate not found.');
            }

            // Idempotent recovery after crash post-switch
            if ((string) ($site->activeReleaseId ?? '') === $releaseId && $release->publishedAt !== null) {
                return [
                    'operationId' => $operationId,
                    'siteId' => $siteId,
                    'releaseId' => $releaseId,
                    'releaseNo' => (int) $release->releaseNo,
                    'previousReleaseId' => $releaseId,
                    'version' => (int) $site->version,
                    'status' => 'succeeded',
                    'manifestDigest' => strtolower((string) $release->manifestDigest),
                ];
            }

            if ((int) $site->version !== $expectedVersion) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Concurrent release changed the active site version.');
            }

            $previousReleaseId = $site->activeReleaseId !== null ? (string) $site->activeReleaseId : null;

            $conn->update(
                'UPDATE sites.releases SET published_at = COALESCE(published_at, pg_catalog.clock_timestamp())'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
                [$companyId, $siteId, $releaseId],
            );

            $updated = $conn->update(
                "UPDATE sites.sites SET active_release_id = ?::uuid, state = 'active', version = version + 1, updated_at = pg_catalog.clock_timestamp()"
                .' WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?',
                [$releaseId, $companyId, $siteId, $expectedVersion],
            );
            if ($updated !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Concurrent release changed the active site version.');
            }

            $eventPayload = [
                'eventType' => 'sites.release.changed',
                'companyId' => $companyId,
                'siteId' => $siteId,
                'hostname' => (string) $site->hostname,
                'releaseId' => $releaseId,
                'releaseNo' => (int) $release->releaseNo,
                'previousReleaseId' => $previousReleaseId,
                'operationId' => $operationId,
                'manifestDigest' => strtolower((string) $release->manifestDigest),
                'version' => $expectedVersion + 1,
            ];

            if ($outboxWriter !== null) {
                $outboxWriter($conn, $eventPayload);
            }

            return [
                'operationId' => $operationId,
                'siteId' => $siteId,
                'releaseId' => $releaseId,
                'releaseNo' => (int) $release->releaseNo,
                'previousReleaseId' => $previousReleaseId,
                'version' => $expectedVersion + 1,
                'status' => 'succeeded',
                'manifestDigest' => strtolower((string) $release->manifestDigest),
            ];
        });
    }

    /**
     * Rollback / re-activate a previously published READY release via CAS.
     *
     * @param (Closure(ConnectionInterface, array<string, mixed>): void)|null $outboxWriter
     * @return array{
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   previousReleaseId: ?string,
     *   version: int,
     *   manifestDigest: string,
     *   reason: string
     * }
     */
    public function activateReadyRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        int $expectedVersion,
        string $reason,
        ?Closure $outboxWriter = null,
        ?ConnectionInterface $db = null,
    ): array {
        if (trim($reason) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.activation_reason_required', 'Activation reason is required.');
        }

        $conn = $this->connection($db);

        return $conn->transaction(function () use ($conn, $companyId, $siteId, $releaseId, $expectedVersion, $reason, $outboxWriter): array {
            $site = $conn->selectOne(
                'SELECT id, hostname, version, domain_claim_id AS "domainClaimId", active_release_id AS "activeReleaseId"'
                .' FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $siteId],
            );
            if ($site === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
            }
            if ($site->domainClaimId === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.domain_not_verified', 'Site domain claim is missing.');
            }
            if ((int) $site->version !== $expectedVersion) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Site version conflict during release activation.');
            }

            $release = $conn->selectOne(
                'SELECT id, release_no AS "releaseNo", encode(manifest_digest, \'hex\') AS "manifestDigest", published_at AS "publishedAt"'
                .' FROM sites.releases WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
                [$companyId, $siteId, $releaseId],
            );
            if ($release === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.release_not_found', 'Release not found.');
            }
            if ($release->publishedAt === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.release_not_ready', 'Only a previously published READY release can be activated.');
            }

            // Re-verify stored manifest_digest against release_pages + page_versions
            $storedDigest = strtolower((string) $release->manifestDigest);
            $recomputed = $this->recomputeReleaseDigestAndMedia($conn, $companyId, $siteId, $releaseId);
            if ($recomputed['manifestDigest'] !== $storedDigest) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.manifest_digest_mismatch', 'Stored release manifest digest does not match release pages.');
            }

            $previousReleaseId = $site->activeReleaseId !== null ? (string) $site->activeReleaseId : null;

            $updated = $conn->update(
                "UPDATE sites.sites SET active_release_id = ?::uuid, state = 'active', version = version + 1, updated_at = pg_catalog.clock_timestamp()"
                .' WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?',
                [$releaseId, $companyId, $siteId, $expectedVersion],
            );
            if ($updated !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Site version conflict during release activation.');
            }

            $eventPayload = [
                'eventType' => 'sites.release.changed',
                'companyId' => $companyId,
                'siteId' => $siteId,
                'hostname' => (string) $site->hostname,
                'releaseId' => $releaseId,
                'releaseNo' => (int) $release->releaseNo,
                'previousReleaseId' => $previousReleaseId,
                'reason' => trim($reason),
                'manifestDigest' => $storedDigest,
                'version' => $expectedVersion + 1,
            ];

            if ($outboxWriter !== null) {
                $outboxWriter($conn, $eventPayload);
            }

            return [
                'siteId' => $siteId,
                'releaseId' => $releaseId,
                'releaseNo' => (int) $release->releaseNo,
                'previousReleaseId' => $previousReleaseId,
                'version' => $expectedVersion + 1,
                'manifestDigest' => $storedDigest,
                'reason' => trim($reason),
            ];
        });
    }

    /**
     * Collect media references for a stored release (used before rollback/activation outside DB transaction).
     *
     * @return array{manifestDigest: string, mediaRefs: list<array{nodeId: string, revisionId: string}>, operationId: string}
     */
    public function inspectReleaseForActivation(
        string $companyId,
        string $siteId,
        string $releaseId,
        ?ConnectionInterface $db = null,
    ): array {
        $conn = $this->connection($db);
        $release = $conn->selectOne(
            'SELECT id, operation_id AS "operationId", published_at AS "publishedAt"'
            .' FROM sites.releases WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
            [$companyId, $siteId, $releaseId],
        );
        if ($release === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.release_not_found', 'Release not found.');
        }
        if ($release->publishedAt === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'sites.release_not_ready', 'Only a previously published READY release can be activated.');
        }

        $recomputed = $this->recomputeReleaseDigestAndMedia($conn, $companyId, $siteId, $releaseId);

        return [
            'manifestDigest' => $recomputed['manifestDigest'],
            'mediaRefs' => $recomputed['mediaRefs'],
            'operationId' => (string) $release->operationId,
        ];
    }

    /**
     * Read release operation status.
     *
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   status: string,
     *   resultRef: ?string,
     *   manifestDigest: string,
     *   publishedAt: ?string
     * }
     */
    public function readOperationStatus(
        string $companyId,
        string $siteId,
        string $operationId,
        ?ConnectionInterface $db = null,
    ): array {
        $conn = $this->connection($db);
        $row = $conn->selectOne(
            'SELECT r.id, r.release_no AS "releaseNo", encode(r.manifest_digest, \'hex\') AS "manifestDigest",'
            .' r.published_at AS "publishedAt", s.active_release_id AS "activeReleaseId"'
            .' FROM sites.releases r'
            .' JOIN sites.sites s ON s.company_id = r.company_id AND s.id = r.site_id'
            .' WHERE r.company_id = ?::uuid AND r.site_id = ?::uuid AND r.operation_id = ?::uuid',
            [$companyId, $siteId, $operationId],
        );
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.release_operation_not_found', 'Release operation not found.');
        }

        $publishedAt = $row->publishedAt !== null ? (string) $row->publishedAt : null;
        $status = $publishedAt !== null ? 'succeeded' : 'queued';

        return [
            'operationId' => $operationId,
            'siteId' => $siteId,
            'releaseId' => (string) $row->id,
            'releaseNo' => (int) $row->releaseNo,
            'status' => $status,
            'resultRef' => $publishedAt !== null ? (string) $row->id : null,
            'manifestDigest' => strtolower((string) $row->manifestDigest),
            'publishedAt' => $publishedAt,
        ];
    }

    /**
     * Resolve a public page strictly from the active release (never drafts).
     *
     * @param array<string, array{publicUrl: string}> $mediaUrlByKey
     * @return array{
     *   siteId: string,
     *   hostname: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   path: string,
     *   title: string,
     *   blocks: list<array<string, mixed>>,
     *   manifestDigest: string,
     *   cacheKey: string
     * }
     */
    public function resolvePublicPage(
        string $companyId,
        string $siteId,
        string $rawPath,
        array $mediaUrlByKey = [],
        ?ConnectionInterface $db = null,
    ): array {
        $path = PublishSiteInput::normalizePath($rawPath);
        $conn = $this->connection($db);

        $row = $conn->selectOne(
            'SELECT s.hostname, s.active_release_id AS "releaseId", r.release_no AS "releaseNo",'
            .' encode(r.manifest_digest, \'hex\') AS "manifestDigest", rp.path, pv.title, pv.blocks'
            .' FROM sites.sites s'
            .' JOIN sites.releases r ON r.company_id = s.company_id AND r.site_id = s.id AND r.id = s.active_release_id'
            .' JOIN sites.release_pages rp ON rp.company_id = r.company_id AND rp.site_id = r.site_id AND rp.release_id = r.id'
            .' JOIN sites.page_versions pv ON pv.company_id = rp.company_id AND pv.site_id = rp.site_id AND pv.page_id = rp.page_id AND pv.revision_no = rp.revision_no'
            ." WHERE s.company_id = ?::uuid AND s.id = ?::uuid AND s.state = 'active' AND s.active_release_id IS NOT NULL AND rp.path = ?",
            [$companyId, $siteId, $path],
        );

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.public_page_not_found', 'Public site page not found.');
        }

        $rawBlocks = is_string($row->blocks)
            ? json_decode($row->blocks, true, 16, JSON_THROW_ON_ERROR)
            : (is_array($row->blocks) ? $row->blocks : []);

        $safeBlocks = $this->projectPublicBlocks($rawBlocks, $mediaUrlByKey);
        $hostname = (string) $row->hostname;
        $releaseId = (string) $row->releaseId;

        return [
            'siteId' => $siteId,
            'hostname' => $hostname,
            'releaseId' => $releaseId,
            'releaseNo' => (int) $row->releaseNo,
            'path' => (string) $row->path,
            'title' => (string) $row->title,
            'blocks' => $safeBlocks,
            'manifestDigest' => strtolower((string) $row->manifestDigest),
            'cacheKey' => sprintf('site:%s:release:%s:path:%s', $hostname, $releaseId, $path),
        ];
    }

    /**
     * @return array{
     *   manifestEntries: list<array{path: string, pageId: string, revisionNo: int, digest: string}>,
     *   mediaRefs: list<array{nodeId: string, revisionId: string}>
     * }
     */
    private function loadAndValidatePageVersions(ConnectionInterface $conn, string $companyId, PublishSiteInput $input): array
    {
        $manifestEntries = [];
        $mediaRefs = [];
        $seenMedia = [];

        foreach ($input->pageRevisions as $entry) {
            $row = $conn->selectOne(
                'SELECT pv.page_id AS "pageId", pv.revision_no AS "revisionNo", pv.blocks, encode(pv.digest, \'hex\') AS "digest"'
                .' FROM sites.page_versions pv'
                .' JOIN sites.pages p ON p.company_id = pv.company_id AND p.site_id = pv.site_id AND p.id = pv.page_id'
                .' WHERE pv.company_id = ?::uuid AND pv.site_id = ?::uuid AND pv.page_id = ?::uuid AND pv.revision_no = ? AND p.archived_at IS NULL',
                [$companyId, $input->siteId, $entry['pageId'], $entry['revisionNo']],
            );
            if ($row === null) {
                throw new DomainProblem(
                    ProblemCategory::NotFound,
                    'sites.page_revision_not_found',
                    sprintf('Page revision %s#%d not found.', $entry['pageId'], $entry['revisionNo']),
                );
            }

            $blocks = is_string($row->blocks)
                ? json_decode($row->blocks, true, 16, JSON_THROW_ON_ERROR)
                : (is_array($row->blocks) ? $row->blocks : []);

            $this->assertBlocksPublishable($blocks);
            foreach ($this->extractMediaRefs($blocks) as $ref) {
                $k = $ref['nodeId'].':'.$ref['revisionId'];
                if (!isset($seenMedia[$k])) {
                    $seenMedia[$k] = true;
                    $mediaRefs[] = $ref;
                }
            }

            $manifestEntries[] = [
                'path' => $entry['path'],
                'pageId' => $entry['pageId'],
                'revisionNo' => $entry['revisionNo'],
                'digest' => strtolower((string) $row->digest),
            ];
        }

        return [
            'manifestEntries' => $manifestEntries,
            'mediaRefs' => $mediaRefs,
        ];
    }

    /**
     * @return array{manifestDigest: string, mediaRefs: list<array{nodeId: string, revisionId: string}>}
     */
    private function recomputeReleaseDigestAndMedia(ConnectionInterface $conn, string $companyId, string $siteId, string $releaseId): array
    {
        $rows = $conn->select(
            'SELECT rp.path, rp.page_id AS "pageId", rp.revision_no AS "revisionNo", pv.blocks, encode(pv.digest, \'hex\') AS "digest"'
            .' FROM sites.release_pages rp'
            .' JOIN sites.page_versions pv ON pv.company_id = rp.company_id AND pv.site_id = rp.site_id AND pv.page_id = rp.page_id AND pv.revision_no = rp.revision_no'
            .' WHERE rp.company_id = ?::uuid AND rp.site_id = ?::uuid AND rp.release_id = ?::uuid'
            .' ORDER BY rp.path ASC',
            [$companyId, $siteId, $releaseId],
        );

        $entries = [];
        $mediaRefs = [];
        $seenMedia = [];
        foreach ($rows as $row) {
            $blocks = is_string($row->blocks)
                ? json_decode($row->blocks, true, 16, JSON_THROW_ON_ERROR)
                : (is_array($row->blocks) ? $row->blocks : []);
            foreach ($this->extractMediaRefs($blocks) as $ref) {
                $k = $ref['nodeId'].':'.$ref['revisionId'];
                if (!isset($seenMedia[$k])) {
                    $seenMedia[$k] = true;
                    $mediaRefs[] = $ref;
                }
            }
            $entries[] = [
                'path' => (string) $row->path,
                'pageId' => strtolower((string) $row->pageId),
                'revisionNo' => (int) $row->revisionNo,
                'digest' => strtolower((string) $row->digest),
            ];
        }

        return [
            'manifestDigest' => $this->computeManifestDigest($siteId, $entries),
            'mediaRefs' => $mediaRefs,
        ];
    }

    /** @param list<array{path: string, pageId: string, revisionNo: int, digest: string}> $entries */
    private function computeManifestDigest(string $siteId, array $entries): string
    {
        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $canonical = $this->jcs->canonicalize(json_encode([
            'schema' => 'sites.release.manifest.v1',
            'siteId' => strtolower($siteId),
            'pages' => $entries,
        ], JSON_THROW_ON_ERROR));

        return hash('sha256', $canonical);
    }

    /** @param array<int|string, mixed> $blocks */
    private function assertBlocksPublishable(array $blocks): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.block_invalid', 'Invalid block structure.');
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'form') {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_blocks_disabled', 'Active form blocks are not permitted before F8.2.');
            }
            if (!in_array($type, self::ALLOWED_PUBLIC_BLOCK_TYPES, true)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.block_type_not_allowed', sprintf('Block type "%s" is not allowed in public releases.', $type));
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            foreach ($props as $key => $value) {
                if (is_string($value) && $this->isForbiddenDirectFilesUrl($value)) {
                    throw new DomainProblem(ProblemCategory::Validation, 'sites.direct_files_url_forbidden', sprintf('Direct Files URLs are forbidden in public block property "%s".', (string) $key));
                }
            }
        }
    }

    /**
     * @param array<int|string, mixed> $blocks
     * @return list<array{nodeId: string, revisionId: string}>
     */
    private function extractMediaRefs(array $blocks): array
    {
        $refs = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $media = $props['media'] ?? null;
            if (is_array($media) && is_string($media['nodeId'] ?? null) && is_string($media['revisionId'] ?? null)) {
                $refs[] = [
                    'nodeId' => strtolower($media['nodeId']),
                    'revisionId' => strtolower($media['revisionId']),
                ];
            }
        }

        return $refs;
    }

    /**
     * @param array<int|string, mixed> $blocks
     * @param array<string, array{publicUrl: string}> $mediaUrlByKey
     * @return list<array<string, mixed>>
     */
    private function projectPublicBlocks(array $blocks, array $mediaUrlByKey): array
    {
        $safe = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if (!in_array($type, self::ALLOWED_PUBLIC_BLOCK_TYPES, true)) {
                continue;
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $cleanProps = [];
            foreach ($props as $key => $value) {
                if ($key === 'media' && is_array($value)) {
                    $nodeId = strtolower((string) ($value['nodeId'] ?? ''));
                    $revisionId = strtolower((string) ($value['revisionId'] ?? ''));
                    $mediaKey = $nodeId.':'.$revisionId;
                    if (isset($mediaUrlByKey[$mediaKey])) {
                        $cleanProps['src'] = $mediaUrlByKey[$mediaKey]['publicUrl'];
                    } elseif (is_string($value['publicCopyKey'] ?? null) && preg_match('/\A[a-zA-Z0-9._-]{16,128}\z/', $value['publicCopyKey']) === 1) {
                        $cleanProps['src'] = '/public-media/'.rawurlencode($value['publicCopyKey']);
                    }
                    continue;
                }
                if (is_string($value) && $this->isForbiddenDirectFilesUrl($value)) {
                    continue;
                }
                $cleanProps[(string) $key] = $value;
            }

            $safe[] = [
                'id' => (string) ($block['id'] ?? ''),
                'type' => $type,
                'props' => $cleanProps,
            ];
        }

        return $safe;
    }

    private function isForbiddenDirectFilesUrl(string $value): bool
    {
        $lower = strtolower($value);

        return str_contains($lower, '/api/v1/files/')
            || str_contains($lower, '/internal/v1/files/')
            || str_contains($lower, 'vaulter://');
    }

    private function connection(?ConnectionInterface $db): ConnectionInterface
    {
        if ($db !== null) {
            return $db;
        }

        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
