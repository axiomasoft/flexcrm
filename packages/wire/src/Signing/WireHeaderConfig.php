<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use InvalidArgumentException;

final readonly class WireHeaderConfig
{
    /** @param list<string> $cells */
    public function __construct(
        public string $prefix,
        public string $localCell,
        public array $cells = ['control-plane', 'crm-core', 'office-files', 'comms-social', 'ai-gateway'],
        public string $controlPlaneCell = 'control-plane',
        public string $signatureSuffix = 'Signature',
    ) {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,63}\z/', $prefix) !== 1
            || !in_array($localCell, $cells, true)
            || !in_array($controlPlaneCell, $cells, true)
            || !in_array($signatureSuffix, ['Signature', 'Context-Sig'], true)
        ) {
            throw new InvalidArgumentException('Invalid Wire header configuration.');
        }

        foreach ($cells as $cell) {
            if (preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $cell) !== 1) {
                throw new InvalidArgumentException('Invalid Wire cell name.');
            }
        }
    }

    public function context(): string
    {
        return $this->prefix.'-Context';
    }

    public function signature(): string
    {
        return $this->prefix.'-'.$this->signatureSuffix;
    }

    public function deadline(): string
    {
        return $this->prefix.'-Deadline-Remaining-Ms';
    }

    public function digest(): string
    {
        return 'X-'.$this->prefix.'-Content-Digest';
    }

    public function operationId(): string
    {
        return $this->prefix.'-Operation-Id';
    }

    public function replayed(): string
    {
        return 'X-'.$this->prefix.'-Idempotency-Replayed';
    }
}
