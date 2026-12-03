<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Mcp;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use stdClass;

final readonly class CrmMcpToolContributor
{
    private const COUNTS = ['sales' => 15, 'tasks' => 9, 'workflows' => 4, 'smart_process' => 3];

    public function __construct(private Application $app, private JcsCanonicalizer $canonicalizer) {}

    /** @return array<string, stdClass> */
    public function descriptors(): array
    {
        $path = $this->app->basePath('../../contracts/crm/mcp-tools.json');
        $raw = is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new LogicException('The published CRM MCP catalog is unavailable.');
        }

        $catalog = json_decode($this->canonicalizer->canonicalize($raw, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        if (!is_array($catalog)) {
            throw new LogicException('Expected a list of CRM MCP descriptors.');
        }

        $tools = [];
        $counts = array_fill_keys(array_keys(self::COUNTS), 0);
        foreach ($catalog as $descriptor) {
            $name = $descriptor->name ?? null;
            if (!$descriptor instanceof stdClass || !is_string($name)
                || preg_match('/\A(sales|tasks|workflows|smart_process)_[a-z][a-z0-9_]+\z/', $name, $parts) !== 1
                || ($descriptor->wire_name ?? null) !== $name || isset($tools[$name])) {
                throw new LogicException('Invalid CRM MCP descriptor identity.');
            }

            $contract = clone $descriptor;
            unset($contract->contract_hash);
            $canonical = $this->canonicalizer->canonicalize(json_encode($contract, JSON_THROW_ON_ERROR), zeroFloat: true);
            if (!is_string($descriptor->contract_hash ?? null)
                || !hash_equals('sha-256:'.hash('sha256', $canonical), $descriptor->contract_hash)) {
                throw new LogicException('The CRM MCP descriptor hash differs from its published contract.');
            }

            $tools[$name] = $descriptor;
            ++$counts[$parts[1]];
        }

        if ($counts !== self::COUNTS) {
            throw new LogicException('Unexpected CRM MCP catalog cardinality.');
        }

        return $tools;
    }
}
