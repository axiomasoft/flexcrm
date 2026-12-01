<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions\RunDocxExchangeJob;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ProcessSignedDocxJob
{
    public function __construct(private RunDocxExchangeJob $run) {}

    /** @param array<string, bool|int|string|null> $payload */
    public function handle(array $payload): void
    {
        $job = $payload['job'] ?? null;
        if (!is_string($job) || !Str::isUuid($job)) {
            throw new InvalidArgumentException('Invalid signed DOCX job identifier.');
        }

        $this->run->execute(DocxQueue::scope($payload), $job);
    }
}
