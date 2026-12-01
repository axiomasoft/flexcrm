<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Mcp;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use stdClass;

final readonly class FilesMcpToolContributor
{
    public function __construct(private Application $app, private JcsCanonicalizer $canonicalizer) {}

    /** @return array<string, stdClass> Canonical name keyed descriptors for the MCP registry. */
    public function descriptors(): array
    {
        $path = $this->app->basePath('../../contracts/files/mcp-tools.json');
        $content = is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new LogicException('The published Files MCP descriptors are unavailable.');
        }

        $descriptors = json_decode($this->canonicalizer->canonicalize($content, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        if (!is_array($descriptors) || count($descriptors) !== 14) {
            throw new LogicException('The Files MCP catalog must contain exactly fourteen descriptors.');
        }

        $tools = [];
        foreach ($descriptors as $definition) {
            if (!$definition instanceof stdClass || !is_string($definition->name ?? null)
                || preg_match('/\A(?:vaulter|office)\.[a-z][a-z0-9_]+\z/D', $definition->name) !== 1
                || ($definition->wire_name ?? null) !== str_replace('.', '_', $definition->name)
                || isset($tools[$definition->name]) || !is_string($definition->contract_hash ?? null)) {
                throw new LogicException('Invalid Files MCP descriptor identity.');
            }

            $contract = clone $definition;
            unset($contract->contract_hash);
            $canonical = $this->canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR), zeroFloat: true);
            if (!hash_equals('sha-256:'.hash('sha256', $canonical), $definition->contract_hash)) {
                throw new LogicException('The Files MCP descriptor hash differs from its published contract.');
            }

            $tools[$definition->name] = $definition;
        }

        return $tools;
    }
}
