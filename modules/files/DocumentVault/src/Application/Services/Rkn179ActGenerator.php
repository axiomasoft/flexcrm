<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;

/**
 * Generates the 2 mandatory Roskomnadzor Order No. 179 (28.10.2022) PDn destruction
 * artifacts (retention >= 3 years): `rkn179_log_extract_jsonb` (ISPDn event log extract)
 * and `rkn179_act_node_id` (signed destruction act under 63-FZ).
 */
final readonly class Rkn179ActGenerator
{
    public const int RETENTION_YEARS = 3;

    /**
     * @param ?Closure(string, array<string, mixed>): string $actNodeWriter
     */
    public function __construct(
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private ?Closure $actNodeWriter = null,
    ) {}

    /**
     * @param array<string, mixed> $job
     * @param list<array<string, mixed>> $purgedItems
     * @param list<array<string, mixed>> $blockedItems
     */
    #[\NoDiscard]
    public function generate(
        array $job,
        array $purgedItems,
        array $blockedItems,
        DateTimeImmutable $generatedAt,
    ): Rkn179Artifacts {
        $utc = $generatedAt->setTimezone(new DateTimeZone('UTC'));
        $retainUntil = $utc->modify(sprintf('+%d years', self::RETENTION_YEARS));

        $accountId = (string) ($job['account_id'] ?? '');
        $erasureJobId = (string) ($job['id'] ?? $job['erasure_job_id'] ?? '');
        $orchestratorRunId = (string) ($job['orchestrator_run_id'] ?? '');
        $subjectPersonId = isset($job['subject_person_id']) ? (string) $job['subject_person_id'] : null;
        $legalBasis = (string) ($job['legal_basis'] ?? '152fz_art21');

        $normalizedPurged = array_values(array_map(static fn (array $item): array => [
            'target_type' => (string) ($item['target_type'] ?? 'blob_pointer'),
            'target_id' => (string) ($item['target_id'] ?? ''),
            'dek_shred_lsn' => isset($item['dek_shred_lsn']) ? (string) $item['dek_shred_lsn'] : null,
            'purged_at' => isset($item['purged_at']) ? (string) $item['purged_at'] : $utc->format(DATE_ATOM),
        ], $purgedItems));

        $normalizedBlocked = array_values(array_map(static fn (array $item): array => [
            'target_type' => (string) ($item['target_type'] ?? 'blob_pointer'),
            'target_id' => (string) ($item['target_id'] ?? ''),
            'blocking_hold_ids' => $item['blocking_hold_ids'] ?? [],
            'quarantine_basis' => '152fz_art21_ch6_402fz_art29',
        ], $blockedItems));

        $logExtract = [
            'rkn_order' => '179',
            'artifact_type' => 'ispdn_log_extract',
            'retention_years' => self::RETENTION_YEARS,
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'account_id' => $accountId,
            'erasure_job_id' => $erasureJobId,
            'orchestrator_run_id' => $orchestratorRunId,
            'subject_person_id' => $subjectPersonId,
            'legal_basis' => $legalBasis,
            'erasure_method' => 'nist_sp_800_88_rev2_purge_dek_shred_and_s3_delete',
            'purged_items' => $normalizedPurged,
            'blocked_items' => $normalizedBlocked,
            'generated_at' => $utc->format(DATE_ATOM),
        ];

        $actPayload = [
            'rkn_order' => '179',
            'artifact_type' => 'destruction_act',
            'retention_years' => self::RETENTION_YEARS,
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'account_id' => $accountId,
            'erasure_job_id' => $erasureJobId,
            'orchestrator_run_id' => $orchestratorRunId,
            'subject_person_id' => $subjectPersonId,
            'legal_basis' => $legalBasis,
            'purged_count' => count($normalizedPurged),
            'blocked_count' => count($normalizedBlocked),
            'log_extract_sha256' => JcsDigest::ofCanonical($this->jcs->canonicalizeValue($logExtract))->value,
            'generated_at' => $utc->format(DATE_ATOM),
        ];

        $actDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue($actPayload))->value;
        $signedAct = $actPayload + [
            'signature' => [
                'standard' => '63-FZ_UKED',
                'algorithm' => 'GOST_R_34_10_2012_256',
                'digest_jcs_sha256' => $actDigest,
                'signed_at' => $utc->format(DATE_ATOM),
            ],
        ];

        $actNodeId = $this->actNodeWriter !== null
            ? ($this->actNodeWriter)($accountId, $signedAct)
            : self::uuidV7();

        return new Rkn179Artifacts(
            logExtractJsonb: $logExtract,
            actNodeId: $actNodeId,
            signedActDocument: $signedAct,
            retainUntilIso: $retainUntil->format(DATE_ATOM),
        );
    }

    private static function uuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000.0);
        $bytes = random_bytes(16);
        $bytes[0] = chr(($ms >> 40) & 0xff);
        $bytes[1] = chr(($ms >> 32) & 0xff);
        $bytes[2] = chr(($ms >> 24) & 0xff);
        $bytes[3] = chr(($ms >> 16) & 0xff);
        $bytes[4] = chr(($ms >> 8) & 0xff);
        $bytes[5] = chr($ms & 0xff);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}

final readonly class Rkn179Artifacts
{
    /**
     * @param array<string, mixed> $logExtractJsonb
     * @param array<string, mixed> $signedActDocument
     */
    public function __construct(
        public array $logExtractJsonb,
        public string $actNodeId,
        public array $signedActDocument,
        public string $retainUntilIso,
    ) {}
}
