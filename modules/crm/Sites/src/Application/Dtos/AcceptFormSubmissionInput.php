<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Dtos;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class AcceptFormSubmissionInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const int MAX_PAYLOAD_BYTES = 32768;

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $consent
     */
    public function __construct(
        public string $slug,
        public string $releaseId,
        public string $formVersionId,
        public array $fields,
        public array $consent,
        public string $clientSubmissionId,
        public string $sessionToken,
        public string $pagePath = '/',
    ) {
        if (trim($slug) === '' || strlen($slug) > 96) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.form_slug_invalid', 'Invalid form slug.');
        }
        if (preg_match(self::UUID_PATTERN, $releaseId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.release_id_invalid', 'Invalid release UUID.');
        }
        if (preg_match(self::UUID_PATTERN, $formVersionId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.form_version_invalid', 'Invalid formVersion UUID.');
        }
        if (trim($clientSubmissionId) === '' || strlen($clientSubmissionId) > 128) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.client_submission_id_invalid', 'clientSubmissionId is required.');
        }
        if (trim($sessionToken) === '' || strlen($sessionToken) > 256) {
            throw new DomainProblem(ProblemCategory::Authorization, 'sites.session_required', 'Signed visitor session token is required.');
        }

        $encodedSize = strlen(json_encode(['fields' => $fields, 'consent' => $consent], JSON_THROW_ON_ERROR));
        if ($encodedSize > self::MAX_PAYLOAD_BYTES) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.payload_too_large', 'Form submission exceeds 32 KiB limit.');
        }
    }

    /**
     * Deterministic UUIDv5-like operation ID derived from (host, siteId, formVersionId, clientSubmissionId).
     */
    public function deriveOperationId(string $hostname, string $siteId): string
    {
        $hash = hash('sha256', strtolower($hostname).'|'.strtolower($siteId).'|'.strtolower($this->formVersionId).'|'.$this->clientSubmissionId);

        return sprintf(
            '%s-%s-5%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex((hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80).substr($hash, 18, 2),
            substr($hash, 20, 12),
        );
    }

    /**
     * Canonical SHA-256 digest (32 raw bytes) of the submitted input (S02).
     */
    public function payloadDigestBinary(): string
    {
        $fields = $this->fields;
        ksort($fields);
        $consent = $this->consent;
        ksort($consent);
        $canonical = json_encode([
            'slug' => $this->slug,
            'formVersion' => strtolower($this->formVersionId),
            'fields' => $fields,
            'consent' => $consent,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $canonical, true);
    }
}
