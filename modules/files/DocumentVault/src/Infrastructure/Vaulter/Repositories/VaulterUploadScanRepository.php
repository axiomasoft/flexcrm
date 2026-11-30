<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use LogicException;
use Vaulter\Drive\Actions\Content\ClaimScanWorkAction;
use Vaulter\Drive\Actions\Content\SettleScanWorkAction;
use Vaulter\Drive\Enums\ScanStatus;
use Vaulter\Drive\Models\Content\ScanObligation;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Repositories\Content\ScanObligationRepository;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Enums\Cas\ScanVerdict;

final readonly class VaulterUploadScanRepository
{
    public function __construct(
        private ClaimScanWorkAction $claim,
        private SettleScanWorkAction $settle,
        private ScanObligationRepository $work,
    ) {}

    /** Records the clean verdict on the exact bytes admitted before the transaction. */
    public function record(FileRevision $revision, string $sha256, int $size): void
    {
        $obligations = ScanObligation::query()->where('revision_id', $revision->id)
            ->where('tenant_id', $revision->tenant_id)
            ->where('scanner_key', 'clamav')->where('scanner_version', '1.5.5')->where('policy_version', 'flexcrm-av-v1')
            ->where('state', 'pending')->orderBy('id')->get();
        foreach ($obligations as $obligation) {
            if ($obligation->sha256 !== $sha256 || $obligation->size_bytes !== $size
                || (string) $obligation->blob_id !== (string) $revision->blob_id) {
                throw new LogicException('Vault scan intent differs from the verified upload.');
            }
            $attempt = $this->claim->execute($obligation->id, $obligation->generation, $this->work->now());
            if ($attempt === null || !$this->settle->execute($attempt, new ScanResult(ScanVerdict::Clean))) {
                throw new LogicException('Vault scan evidence could not be committed.');
            }
        }
        $revision->refresh();
        if ($revision->scan_status !== ScanStatus::Clean->value) {
            throw new LogicException('Vault upload requires a verified clean scan.');
        }
    }
}
