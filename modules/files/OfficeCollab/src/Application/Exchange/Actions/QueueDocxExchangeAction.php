<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxArchiveGuardPort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxJob;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;

final readonly class QueueDocxExchangeAction
{
    public const string MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function __construct(
        private DocxExchangeJobs $jobs,
        private DocxArtifactStore $artifacts,
        private DocxArchiveGuardPort $guard,
    ) {}

    public function execute(ScopeContext $scope, Authorizable $actor, string $node, string $key, ?string $docx): DocxJob
    {
        $kind = $docx === null ? 'export' : 'import';
        $fingerprint = hash('sha256', $kind.':'.($docx === null ? '' : hash('sha256', $docx)));
        $existing = $this->jobs->replay($scope, $actor, $node, $kind, $key, $fingerprint);
        if ($existing !== null) {
            return $existing;
        }

        $source = $this->jobs->source($scope, $actor, $node, $kind);
        if ($docx !== null) {
            $this->guard->assertSafe($docx);
        }
        $job = (string) Str::uuid7();
        $blob = $this->artifacts->store(
            $scope, $source->drive, $job,
            $docx ?? json_encode($source->document, JSON_THROW_ON_ERROR),
            $docx === null ? 'application/json' : self::MIME,
        );

        return $this->jobs->register($scope, $actor, $node, $job, $kind, $key, $fingerprint, $blob, $source);
    }
}
