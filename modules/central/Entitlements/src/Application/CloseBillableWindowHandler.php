<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application;

use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosurePort;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class CloseBillableWindowHandler
{
    public function __construct(private BillableWindowClosurePort $windows, private ClockInterface $clock) {}

    /** @return array{payload_jcs: string, signature_ed25519: string}|null */
    public function handle(
        string $spaceId,
        string $windowId,
        string $installationRef,
        string $sellerRef,
        string $environment,
        string $sourceRef,
    ): ?array {
        foreach ([$spaceId, $windowId] as $id) {
            if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) !== 1) {
                throw new InvalidArgumentException('Invalid billable window identity.');
            }
        }
        if (!in_array($environment, ['test', 'live'], true) || $sellerRef === '' || $sourceRef === '' || $installationRef === '') {
            throw new InvalidArgumentException('A billable window requires its billing destination.');
        }

        return $this->windows->close($spaceId, $windowId, $installationRef, $sellerRef, $environment, $sourceRef, $this->clock->now());
    }
}
