<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Runtime;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use InvalidArgumentException;
use JsonException;

final readonly class WorkflowFingerprint
{
    public function __construct(private JcsCanonicalizer $canonicalizer) {}

    public function encode(mixed $data): string
    {
        try {
            return $this->canonicalizer->canonicalize(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
        } catch (InvalidArgumentException|JsonException) {
            throw WorkflowsProblems::fromCode('WFL_INVALID_JSON');
        }
    }

    public function digest(mixed $data): string
    {
        return 'sha-256:'.hash('sha256', $this->encode($data));
    }

    public function operation(array $parts): string
    {
        return 'wf1:'.hash('sha256', $this->encode($parts));
    }
}
