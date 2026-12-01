<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\UnsafeDocx;
use RuntimeException;
use Throwable;

final readonly class RunDocxExchangeJob
{
    public function __construct(
        private DocxExchangeJobs $jobs,
        private DocxArtifactStore $artifacts,
        private DocxExchangePort $converter,
    ) {}

    public function execute(ScopeContext $scope, string $job): void
    {
        $claim = $this->jobs->claim($scope, $job);
        if ($claim === null) {
            return;
        }

        $output = null;
        $error = null;
        try {
            $source = $this->artifacts->read($scope, $claim->source);
            if ($claim->kind === 'import') {
                $bytes = json_encode($this->converter->import($job, $source), JSON_THROW_ON_ERROR);
                $mime = 'application/json';
            } else {
                $document = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($document) || ($document['type'] ?? null) !== 'doc') {
                    throw new RuntimeException('Invalid TipTap exchange source.');
                }
                $bytes = $this->converter->export($job, $document);
                $mime = QueueDocxExchangeAction::MIME;
            }

            $output = $this->artifacts->store($scope, $claim->drive, $job, $bytes, $mime);
        } catch (UnsafeDocx) {
            $error = 'unsafe_docx';
        } catch (UploadRefusal $failure) {
            $error = $failure->problem;
        } catch (RuntimePoisonedException $failure) {
            throw $failure;
        } catch (Throwable) {
            $error = 'exchange_failed';
        }

        $this->jobs->finish($scope, $claim, $output, $error);
    }
}
