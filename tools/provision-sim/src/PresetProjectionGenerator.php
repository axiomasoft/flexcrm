<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use InvalidArgumentException;
use RuntimeException;

/**
 * Generates and verifies deterministic JSON projections of PresetRegistry
 * into tools/provision-sim/presets/{manifest,<preset>}.json.
 */
final class PresetProjectionGenerator
{
    public function __construct(
        private readonly PresetRegistry $registry,
        private readonly string $presetsDirectory,
    ) {}

    /**
     * Render all preset files plus manifest.json in deterministic key-sorted form.
     *
     * @return array<string, string> Map of relative filename => UTF-8 JSON content
     */
    public function render(?string $profile = null): array
    {
        $resolvedProfile = $this->registry->profile($profile);
        $presets = $this->registry->all($resolvedProfile);
        $rendered = [];
        $manifestEntries = [];

        foreach ($presets as $name => $definition) {
            $fileName = $name.'.json';
            $normalized = $this->sortKeysRecursive([
                'schema_version' => '1.0.0',
                'profile' => $resolvedProfile,
                'preset' => $definition,
            ]);
            $json = $this->encodePretty($normalized);
            $jcsDigest = hash('sha256', $this->encodeCompact($normalized));
            $rendered[$fileName] = $json;
            $manifestEntries[] = $this->sortKeysRecursive([
                'name' => $name,
                'file' => $fileName,
                'db_count' => $definition['db_count'],
                'org_mode' => $definition['org_mode'],
                'base_plan_version' => $definition['base_plan_version'] ?? null,
                'funding_mode' => $definition['funding_mode'],
                'vertical_slots' => $definition['vertical_slots'] ?? [],
                'sha256' => $jcsDigest,
            ]);
        }

        $manifest = $this->sortKeysRecursive([
            'schema_version' => '1.0.0',
            'generator' => 'PresetRegistry',
            'active_profile' => $resolvedProfile,
            'funding_mode_by_profile' => PresetRegistry::FUNDING_MODE_BY_PROFILE,
            'presets' => array_keys($presets),
            'preset_details' => $manifestEntries,
        ]);
        $rendered['manifest.json'] = $this->encodePretty($manifest);

        return $rendered;
    }

    /**
     * Export deterministic JSON projections into tools/provision-sim/presets.
     *
     * @return array<string, mixed>
     */
    public function export(?string $profile = null): array
    {
        if (!is_dir($this->presetsDirectory) && !mkdir($this->presetsDirectory, 0775, true) && !is_dir($this->presetsDirectory)) {
            throw new RuntimeException(sprintf('Unable to create presets directory "%s".', $this->presetsDirectory));
        }

        $files = $this->render($profile);
        $written = [];

        foreach ($files as $name => $content) {
            $target = $this->presetsDirectory.'/'.$name;
            $tmp = tempnam($this->presetsDirectory, 'preset_');
            if ($tmp === false) {
                throw new RuntimeException(sprintf('Unable to allocate temporary file for "%s".', $target));
            }
            if (file_put_contents($tmp, $content, LOCK_EX) === false || !chmod($tmp, 0664) || !rename($tmp, $target)) {
                @unlink($tmp);
                throw new RuntimeException(sprintf('Failed atomic write to "%s".', $target));
            }
            $written[] = $name;
        }

        sort($written);

        return [
            'ok' => true,
            'action' => 'export',
            'profile' => $this->registry->profile($profile),
            'directory' => $this->presetsDirectory,
            'files' => $written,
        ];
    }

    /**
     * Check on-disk preset JSONs against PresetRegistry without modifying files.
     *
     * @return array<string, mixed>
     */
    public function check(?string $profile = null): array
    {
        $expected = $this->render($profile);
        $drifts = [];
        $checked = [];

        foreach ($expected as $name => $expectedContent) {
            $path = $this->presetsDirectory.'/'.$name;
            $checked[] = $name;
            if (!is_file($path)) {
                $drifts[] = ['file' => $name, 'reason' => 'missing'];
                continue;
            }
            $actualContent = file_get_contents($path);
            if ($actualContent === false) {
                $drifts[] = ['file' => $name, 'reason' => 'unreadable'];
                continue;
            }
            if (!hash_equals($expectedContent, $actualContent)) {
                $drifts[] = ['file' => $name, 'reason' => 'content_drift'];
            }
        }

        if (is_dir($this->presetsDirectory)) {
            $diskFiles = glob($this->presetsDirectory.'/*.json') ?: [];
            foreach ($diskFiles as $diskPath) {
                $base = basename($diskPath);
                if (!array_key_exists($base, $expected)) {
                    $drifts[] = ['file' => $base, 'reason' => 'unexpected_file'];
                }
            }
        }

        sort($checked);

        return [
            'ok' => $drifts === [],
            'action' => 'check',
            'in_sync' => $drifts === [],
            'profile' => $this->registry->profile($profile),
            'checked_files' => $checked,
            'drift' => $drifts,
        ];
    }

    private function sortKeysRecursive(mixed $value): mixed
    {
        if (is_float($value)) {
            throw new InvalidArgumentException('Floating-point numbers are forbidden in preset projections.');
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->sortKeysRecursive(...), $value);
        }

        $sorted = [];
        foreach ($value as $k => $v) {
            $sorted[(string) $k] = $this->sortKeysRecursive($v);
        }
        uksort($sorted, static fn (string $a, string $b): int => strcmp(
            mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
        ));

        return $sorted;
    }

    private function encodePretty(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";
    }

    private function encodeCompact(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
}
