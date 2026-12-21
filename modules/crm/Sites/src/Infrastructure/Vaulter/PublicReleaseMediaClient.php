<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Vaulter;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Inter-app client for Files/Vaulter public release media grants (Sites -> Files).
 *
 * All remote I/O executes outside database transactions (S04).
 * Public HTML renders only opaque publicCopyKey URLs, never raw private Files URLs.
 */
final readonly class PublicReleaseMediaClient
{
    public const string WIRE_OPERATION = 'files.sites.release_media.grant';
    public const string WIRE_PATH = '/internal/v1/files/sites/release-media/grant';

    /**
     * @param (Closure(array{
     *   companyId: string,
     *   siteRef: string,
     *   releaseOperationId: string,
     *   nodeId: string,
     *   revisionId: string,
     *   mode: string
     * }): array{
     *   status: string,
     *   grantId?: string,
     *   publicCopyKey?: string,
     *   digest?: string,
     *   reasonCode?: string
     * })|null $transport
     */
    public function __construct(
        private ?Closure $transport = null,
        private string $publicMediaBaseUrl = '/public-media',
    ) {}

    /**
     * Request a scoped Files grant for a specific media revision for a release operation.
     *
     * @return array{
     *   grantId: string,
     *   nodeId: string,
     *   revisionId: string,
     *   publicCopyKey: string,
     *   publicUrl: string,
     *   digest: string
     * }
     */
    public function grantReleaseMedia(
        string $companyId,
        string $siteId,
        string $releaseOperationId,
        string $nodeId,
        string $revisionId,
    ): array {
        $response = $this->invokeTransport([
            'companyId' => $companyId,
            'siteRef' => $siteId,
            'releaseOperationId' => $releaseOperationId,
            'nodeId' => $nodeId,
            'revisionId' => $revisionId,
            'mode' => 'grant',
        ]);

        if (($response['status'] ?? '') !== 'granted') {
            $reason = is_string($response['reasonCode'] ?? null) ? $response['reasonCode'] : 'media_grant_denied';
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'sites.media_grant_revoked',
                sprintf('Files denied public release grant for media %s (%s).', $nodeId, $reason),
            );
        }

        $grantId = (string) ($response['grantId'] ?? '');
        $publicCopyKey = (string) ($response['publicCopyKey'] ?? '');
        $digest = (string) ($response['digest'] ?? '');

        if ($grantId === '' || $publicCopyKey === '' || preg_match('/\A[a-zA-Z0-9._-]{16,128}\z/', $publicCopyKey) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Unavailable,
                'sites.media_grant_invalid',
                'Files returned an invalid public media copy key.',
            );
        }

        return [
            'grantId' => $grantId,
            'nodeId' => $nodeId,
            'revisionId' => $revisionId,
            'publicCopyKey' => $publicCopyKey,
            'publicUrl' => rtrim($this->publicMediaBaseUrl, '/').'/'.rawurlencode($publicCopyKey),
            'digest' => $digest,
        ];
    }

    /**
     * Re-verify that all media grants for a release remain active (used before CAS and rollback).
     *
     * @param list<array{nodeId: string, revisionId: string}> $mediaRefs
     * @return array<string, array{
     *   grantId: string,
     *   nodeId: string,
     *   revisionId: string,
     *   publicCopyKey: string,
     *   publicUrl: string,
     *   digest: string
     * }>
     */
    public function verifyAllGrants(
        string $companyId,
        string $siteId,
        string $releaseOperationId,
        array $mediaRefs,
    ): array {
        $verified = [];
        foreach ($mediaRefs as $ref) {
            $key = $ref['nodeId'].':'.$ref['revisionId'];
            if (isset($verified[$key])) {
                continue;
            }
            $verified[$key] = $this->grantReleaseMedia(
                $companyId,
                $siteId,
                $releaseOperationId,
                $ref['nodeId'],
                $ref['revisionId'],
            );
        }

        return $verified;
    }

    /**
     * @param array{
     *   companyId: string,
     *   siteRef: string,
     *   releaseOperationId: string,
     *   nodeId: string,
     *   revisionId: string,
     *   mode: string
     * } $payload
     * @return array{
     *   status: string,
     *   grantId?: string,
     *   publicCopyKey?: string,
     *   digest?: string,
     *   reasonCode?: string
     * }
     */
    private function invokeTransport(array $payload): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($payload);
        }

        throw new DomainProblem(
            ProblemCategory::Unavailable,
            'sites.media_client_unconfigured',
            'Files public release media transport is not configured.',
        );
    }
}
