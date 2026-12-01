<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

interface UsageRelayPort
{
    public function assertIdle(): void;

    public function window(string $spaceId, string $windowId): object;

    public function completed(object $window): bool;

    public function position(object $window): string;

    /** @return list<array{sequence: string, line: object}> */
    public function poll(object $window, string $after): array;

    public function ingest(object $window, object $line): string;

    public function acknowledge(object $window, object $line, string $receipt): void;

    /** @return array{payload_jcs: string, signature_ed25519: string}|null */
    public function closure(object $window): ?array;

    /**
     * @param array{payload_jcs: string, signature_ed25519: string} $closure
     * @return array{observation_id: int, generation: int, watermark: string}
     */
    public function observe(object $window, array $closure, string $position): array;

    /** @param array{observation_id: int, generation: int, watermark: string} $receipt */
    public function checkpoint(object $window, array $receipt): void;
}
