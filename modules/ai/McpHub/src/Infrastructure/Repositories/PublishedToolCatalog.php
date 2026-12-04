<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Repositories;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use RuntimeException;
use stdClass;

final readonly class PublishedToolCatalog implements McpToolContributor
{
    public function __construct(private string $path, private JcsCanonicalizer $jcs) {}

    public function descriptors(): iterable
    {
        $source = is_readable($this->path) ? file_get_contents($this->path) : false;
        if ($source === false) {
            throw new RuntimeException('Published MCP catalog unavailable.');
        }
        $this->jcs->canonicalize($source, zeroFloat: true);
        $decoded = json_decode($source, flags: JSON_THROW_ON_ERROR);
        $tools = ($decoded instanceof stdClass && isset($decoded->tools) && is_array($decoded->tools))
            ? $decoded->tools
            : $decoded;
        if (!is_array($tools) || $tools === []) {
            throw new RuntimeException('Published MCP catalog is empty or invalid.');
        }
        foreach ($tools as $tool) {
            if (!$tool instanceof stdClass) {
                throw new RuntimeException('Published MCP tool descriptor is invalid.');
            }
            yield $tool;
        }
    }
}
