<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Request\Services;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use InvalidArgumentException;
use JsonException;

final readonly class ConversionInput
{
    /** @param array<string, mixed> $fields */
    private function __construct(
        public string $canonical,
        public int $version,
        public ?string $pipelineId,
        private array $fields,
    ) {}

    public static function parse(string $key, string $raw, JcsCanonicalizer $jcs): self
    {
        if (preg_match('/\A[!-~]{1,128}\z/', $key) !== 1 || strlen($raw) > 16384) {
            throw SalesProblems::invalidInput();
        }
        try {
            $canonical = $jcs->canonicalize($raw, zeroFloat: true);
            $fields = json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException) {
            throw SalesProblems::invalidInput();
        }
        if (!is_array($fields) || !is_int($fields['version'] ?? null) || $fields['version'] < 1
            || array_diff(array_keys($fields), ['version', 'pipeline_id', 'crm_company_id', 'contact_id', 'company_name', 'contact_name', 'title']) !== []) {
            throw SalesProblems::invalidInput();
        }
        foreach (['pipeline_id', 'crm_company_id', 'contact_id'] as $field) {
            if (isset($fields[$field])) {
                if (!is_string($fields[$field])
                    || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $fields[$field]) !== 1) {
                    throw SalesProblems::invalidInput();
                }
                $fields[$field] = strtolower($fields[$field]);
            }
        }
        foreach (['company_name' => 255, 'contact_name' => 380, 'title' => 255] as $field => $limit) {
            if (isset($fields[$field]) && (!is_string($fields[$field]) || trim($fields[$field]) === '' || mb_strlen($fields[$field]) > $limit)) {
                throw SalesProblems::invalidInput();
            }
        }
        if ((isset($fields['crm_company_id'], $fields['company_name'])) || isset($fields['contact_id'], $fields['contact_name'])) {
            throw SalesProblems::invalidInput();
        }

        return new self($canonical, $fields['version'], $fields['pipeline_id'] ?? null, $fields);
    }

    /** @return array<string, mixed> */
    public function writableFields(): array
    {
        return array_intersect_key($this->fields, array_flip(['title', 'pipeline_id', 'crm_company_id', 'contact_id']));
    }

    /** @param array<string, mixed> $source @return array<string, mixed> */
    public function cards(array $source, SalesEntity $entity): array
    {
        $columns = ['crm_company_id', 'contact_id', 'company_name', 'contact_name'];
        $cards = array_intersect_key($this->fields, array_flip($columns));
        if ($entity === SalesEntity::Lead) {
            foreach (['crm_company_id' => 'company_name', 'contact_id' => 'contact_name'] as $id => $name) {
                if (!isset($cards[$id]) && !isset($cards[$name])) {
                    $cards[$id] = $source[$id] ?? null;
                }
            }
        }

        return $cards;
    }

    /**
     * @param array<string, mixed> $record
     * @param array{company: ?string, contact: ?string} $cards
     * @return array<string, mixed>
     */
    public function targetFields(SalesEntity $source, array $record, array $cards, string $actorId, SalesEntity $target): array
    {
        $amount = $record['estimated_amount_minor'] ?? 0;
        $fields = [
            'title' => $this->fields['title'] ?? $record['subject'] ?? $record['title'],
            'owner_id' => $record['owner_id'] ?? $actorId, 'owner_department_id' => $record['owner_department_id'],
            'crm_company_id' => $cards['company'], 'currency' => $record['currency'],
            'source_id' => $record['source_id'], 'source_request_id' => $source === SalesEntity::Request ? $record['id'] : $record['source_request_id'],
        ];
        if ($target === SalesEntity::Lead) {
            return $fields + ['contact_id' => $cards['contact'], 'estimated_amount_minor' => $record['estimated_amount_minor']];
        }

        return $fields + [
            'source_lead_id' => $source === SalesEntity::Lead ? $record['id'] : null,
            'subtotal_minor' => $amount, 'amount_minor' => $amount, 'base_currency' => $record['currency'], 'amount_base_minor' => $amount,
        ];
    }
}
