<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;
use Tenant\Postgres\Exceptions\RetentionHistoryMissing;

final class S3RecoveryAnchor implements RecoveryAnchor
{
    /** @var array{generation: string, entries: array<string, array<string, mixed>>, etag: string}|null */
    private ?array $cached = null;

    public function __construct(private readonly S3ObjectStore $objects) {}

    /** Call only when commissioning a new independent anchor. */
    public function initialize(): string
    {
        $generation = bin2hex(random_bytes(16));
        $this->save($generation, [], 'If-None-Match', '*');

        return $generation;
    }

    public function generation(): string
    {
        return $this->read()['generation'];
    }

    public function entries(): array
    {
        return $this->read()['entries'];
    }

    public function remember(string $keyHash, array $original): void
    {
        $current = $this->read();
        if (preg_match('/\A[a-f0-9]{64}\z/', $keyHash) !== 1 || ($original['generation'] ?? null) !== $current['generation']) {
            throw new RecoveryUnsupported('Recovery generation or operation key does not match.');
        }

        $entries = $current['entries'];
        if (isset($entries[$keyHash])) {
            if (self::canonical($entries[$keyHash]) !== self::canonical($original)) {
                throw new RetentionHistoryMissing('Original recovery anchor entry differs.');
            }

            return;
        }

        $entries[$keyHash] = $original;
        $this->save($current['generation'], $entries, 'If-Match', $current['etag']);
    }

    public function advance(string $expectedGeneration): string
    {
        $current = $this->read();
        if ($current['generation'] !== $expectedGeneration) {
            throw new RecoveryUnsupported('Recovery generation does not match.');
        }

        $generation = bin2hex(random_bytes(16));
        $this->save($generation, $current['entries'], 'If-Match', $current['etag']);

        return $generation;
    }

    /** @return array{generation: string, entries: array<string, array<string, mixed>>, etag: string} */
    private function read(): array
    {
        // A conditional read revalidates the cache even when another process rotated the anchor.
        $response = $this->objects->get('anchor.json', $this->cached['etag'] ?? null);
        if ($response['status'] === 304 && $this->cached !== null) {
            return $this->cached;
        }

        $this->cached = null;
        $etag = $response['etag'];
        if ($response['status'] !== 200 || $etag === null || preg_match('/\A"[!#-~]+"\z/', $etag) !== 1) {
            throw new RecoveryUnsupported('Independent recovery anchor is unavailable.');
        }

        $json = (new JcsCanonicalizer())->canonicalize($response['body'], zeroFloat: true);
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $generation = $data['generation'] ?? null;
        $entries = $data['entries'] ?? null;
        if (!is_string($generation) || preg_match('/\A[a-f0-9]{32}\z/', $generation) !== 1 || !is_array($entries)) {
            throw new RecoveryUnsupported('Invalid recovery anchor.');
        }
        foreach ($entries as $key => $entry) {
            if (!is_string($key) || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1
                || !is_array($entry) || !is_string($entry['generation'] ?? null)
                || preg_match('/\A[a-f0-9]{32}\z/', $entry['generation']) !== 1) {
                throw new RecoveryUnsupported('Invalid recovery anchor entry.');
            }
        }

        return $this->cached = ['generation' => $generation, 'entries' => $entries, 'etag' => $etag];
    }

    /** @param array<string, array<string, mixed>> $entries */
    private function save(string $generation, array $entries, string $condition, string $tag): void
    {
        $body = self::canonical(['generation' => $generation, 'entries' => (object) $entries]);
        $this->cached = null;
        $status = $this->objects->put('anchor.json', $body, $condition, $tag);
        if ($status !== 200) {
            throw new RecoveryUnsupported('Conditional recovery anchor write failed (HTTP '.$status.').');
        }
    }

    /** @param array<string, mixed> $value */
    private static function canonical(array $value): string
    {
        return (new JcsCanonicalizer())->canonicalize(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );
    }
}
