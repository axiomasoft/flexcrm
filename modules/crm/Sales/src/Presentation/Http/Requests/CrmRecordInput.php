<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Contact\CompanyLinkRule;
use FlexCrm\Modules\Sales\Domain\Counterparty\FiasAddress;
use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Counterparty\Kpp;
use FlexCrm\Modules\Sales\Domain\Counterparty\Ogrn;
use FlexCrm\Modules\Sales\Domain\Pipeline\StageRule;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmJsonDecoder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

final class CrmRecordInput
{
    private const UUID = 'regex:/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D';
    private const BANK_FIELDS = ['bik', 'corr_account', 'settlement_account', 'iban', 'swift_bic'];

    /** @return array<string, string> */
    private static function rules(RecordType $type): array
    {
        $tax = ['inn' => 'nullable|string|max:12', 'kpp' => 'nullable|string|max:9', 'ogrn' => 'nullable|string|max:15'];
        $channels = ['primary_phone' => 'nullable|string|max:40', 'primary_email' => 'nullable|string|max:320'];
        $code = 'required|string|max:64';
        $order = 'integer|between:-2147483648,2147483647';

        return match ($type) {
            RecordType::Company => [
                'name' => 'required|string|max:380', 'entity_kind' => 'required|in:rf_org,rf_ip,foreign,individual,other',
                ...$tax, ...$channels, 'foreign_tax_id' => 'nullable|string|max:64',
                'country_iso2' => 'nullable|regex:/\A[A-Z]{2}\z/', 'domain_root' => 'nullable|string|max:253',
                'industry_code' => 'nullable|string|max:32',
            ],
            RecordType::Contact => [
                'full_name' => 'required|string|max:380', ...$channels,
                'first_name' => 'nullable|string|max:126', 'last_name' => 'nullable|string|max:126',
                'middle_name' => 'nullable|string|max:126',
            ],
            RecordType::Pipeline => [
                'name' => 'required|string|max:160', 'code' => $code, 'entity_type' => 'required|in:request,lead,deal,both',
                'transition_mode' => 'in:free,sequential_forward,strict_graph', 'is_default' => 'boolean',
                'allow_reopen' => 'boolean', 'default_currency' => 'regex:/\A[A-Z]{3}\z/', 'sort_order' => $order,
            ],
            RecordType::Stage => [
                'pipeline_id' => 'required|'.self::UUID, 'name' => 'required|string|max:160', 'code' => $code,
                'semantics' => 'required|in:open,won,lost', 'win_probability' => 'required|integer|between:0,100',
                'default_forecast_category' => 'required|in:'.implode(',', StageRule::FORECAST_CATEGORIES),
                'rotten_enabled' => 'boolean', 'rotten_mode' => 'nullable|in:stage_dwell,no_activity,combined',
                'rotten_after_business_hours' => 'nullable|integer|between:1,2147483647',
                'max_stage_dwell_business_hours' => 'nullable|integer|between:1,2147483647',
                'sort_order' => $order, 'color_hex' => 'nullable|regex:/\A#[a-fA-F0-9]{6}\z/',
            ],
            RecordType::Source => [
                'name' => 'required|string|max:120', 'code' => $code, 'is_active' => 'boolean', 'sort_order' => $order,
                'channel_category' => 'required|in:web_form,widget,email,messenger,telephony,api,internal,vertical,manual,other',
            ],
            RecordType::LostReason => [
                'name' => 'required|string|max:160', 'code' => $code, 'is_active' => 'boolean', 'sort_order' => $order,
                'entity_scope' => 'required|in:all,request,lead,deal',
            ],
            RecordType::Requisite => [
                'preset_type' => 'required|in:rf_org,rf_ip,foreign', 'label' => 'nullable|string|max:160',
                'full_legal_name' => 'required|string|max:512', 'short_legal_name' => 'nullable|string|max:512', ...$tax,
                'okpo' => 'nullable|string|max:14', 'tax_regime' => 'nullable|in:osno,usn_22,usn_10,usn_7,usn_5,usn_exempt,npd,ausn,foreign',
                'default_vat_rate_code' => 'nullable|in:vat_22,vat_10,vat_7,vat_5,vat_0,no_vat',
                'edo_operator_code' => 'nullable|string|max:16', 'edo_participant_id' => 'nullable|string|max:128',
                'legal_address' => 'array', 'actual_address' => 'array', 'postal_address' => 'array',
                'signer_full_name' => 'nullable|string|max:380', 'signer_position' => 'nullable|string|max:160',
                'signer_basis' => 'nullable|string|max:512', 'is_primary' => 'boolean',
            ],
            RecordType::BankAccount => [
                'bank_name' => 'required|string|max:380', 'bank_account' => 'array:'.implode(',', self::BANK_FIELDS),
                'bank_account.bik' => 'nullable|regex:/\A[0-9]{9}\z/', 'bank_account.corr_account' => 'nullable|regex:/\A[0-9]{20}\z/',
                'bank_account.settlement_account' => 'nullable|string|max:34', 'bank_account.iban' => 'nullable|string|max:34',
                'bank_account.swift_bic' => 'nullable|string|max:11', 'currency' => 'regex:/\A[A-Z]{3}\z/', 'is_primary' => 'boolean',
            ],
            RecordType::CompanyLink => [
                'crm_company_id' => 'required|'.self::UUID, 'role_label' => 'nullable|string|max:160',
                'position_title' => 'nullable|string|max:160', 'department_name' => 'nullable|string|max:160',
                'is_primary' => 'boolean', 'is_active' => 'boolean',
                'started_at' => 'nullable|date_format:Y-m-d', 'ended_at' => 'nullable|date_format:Y-m-d',
            ],
        };
    }

    /** @return list<string> */
    public static function fields(RecordType $type): array
    {
        $fields = ['id', ...array_keys(self::rules($type))];
        if ($type === RecordType::Requisite) {
            foreach (['legal_address', 'actual_address', 'postal_address'] as $address) {
                foreach (FiasAddress::fields() as $part) {
                    $fields[] = $address.'.'.$part;
                }
            }
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    public static function record(Request $request, RecordType $type, bool $patch): array
    {
        $rules = self::rules($type);
        if ($patch) {
            unset($rules['pipeline_id'], $rules['crm_company_id']);
            $rules = array_map(static fn (string $rule): string => 'sometimes|'.$rule, $rules);
        }
        $input = self::validated($request, $rules);
        if ($input === []) {
            throw SalesProblems::invalidInput();
        }
        $normalized = self::normalize($input);
        try {
            if ($type === RecordType::Stage) {
                StageRule::assertValid($normalized);
            } elseif ($type === RecordType::CompanyLink) {
                CompanyLinkRule::assertValid($normalized);
            }
        } catch (InvalidArgumentException) {
            throw SalesProblems::invalidInput();
        }

        return $normalized;
    }

    /** @return array<string, string> */
    public static function duplicate(Request $request, RecordType $type): array
    {
        $allowed = $type === RecordType::Contact
            ? ['full_name', 'primary_phone', 'primary_email']
            : ['name', 'primary_phone', 'primary_email', 'inn', 'kpp', 'ogrn', 'domain_root'];
        $rules = array_intersect_key(self::rules($type), array_flip($allowed));
        $rules = array_map(static fn (string $rule): string => 'sometimes|required|'.str_replace(['required|', 'nullable|'], '', $rule), $rules);

        return self::normalize(self::validated($request, $rules));
    }

    /** @return array{survivor_id: string, victim_id: string} */
    public static function mergePreview(Request $request): array
    {
        return self::validated($request, [
            'survivor_id' => 'required|'.self::UUID,
            'victim_id' => 'required|different:survivor_id|'.self::UUID,
        ]);
    }

    /**
     * @return array{
     *     survivor_id: string,
     *     victim_id: string,
     *     expected_versions: array<string, int>|null,
     *     selection: array<string, 'survivor'|'victim'>
     * }
     */
    public static function merge(Request $request, ?RecordType $type = null): array
    {
        if (!$request->isJson()) {
            throw SalesProblems::fromCode('invalid_content_type', 415, 'CRM writes require JSON.');
        }
        $raw = CrmJsonDecoder::decode($request->getContent());
        $allowedTop = ['survivor_id', 'victim_id', 'expected_versions', 'expectedVersions', 'selection'];
        if (array_diff_key($raw, array_flip($allowedTop)) !== []) {
            throw SalesProblems::invalidInput();
        }
        $validator = Validator::make($raw, [
            'survivor_id' => 'required|'.self::UUID,
            'victim_id' => 'required|different:survivor_id|'.self::UUID,
            'expected_versions' => 'sometimes|array',
            'expectedVersions' => 'sometimes|array',
            'selection' => 'sometimes|array',
        ]);
        if ($validator->fails()) {
            throw SalesProblems::invalidInput();
        }
        $survivorId = (string) $raw['survivor_id'];
        $victimId = (string) $raw['victim_id'];

        $expectedVersions = null;
        $rawVersions = $raw['expected_versions'] ?? $raw['expectedVersions'] ?? null;
        if ($rawVersions !== null) {
            if (!is_array($rawVersions) || count($rawVersions) !== 2
                || !array_key_exists($survivorId, $rawVersions) || !array_key_exists($victimId, $rawVersions)
                || !is_int($rawVersions[$survivorId]) || $rawVersions[$survivorId] < 1
                || !is_int($rawVersions[$victimId]) || $rawVersions[$victimId] < 1) {
                throw SalesProblems::invalidInput();
            }
            $expectedVersions = [
                $survivorId => $rawVersions[$survivorId],
                $victimId => $rawVersions[$victimId],
            ];
        }

        $selection = [];
        if (isset($raw['selection'])) {
            $allowedFields = $type !== null
                ? \FlexCrm\Modules\Sales\Application\Merge\Services\EntityMergeService::mergeableFields($type)
                : [];
            foreach ($raw['selection'] as $field => $source) {
                if (!is_string($field) || ($allowedFields !== [] && !in_array($field, $allowedFields, true))
                    || !in_array($source, ['survivor', 'victim'], true)) {
                    throw SalesProblems::invalidInput();
                }
                $selection[$field] = $source;
            }
        }

        return [
            'survivor_id' => $survivorId,
            'victim_id' => $victimId,
            'expected_versions' => $expectedVersions,
            'selection' => $selection,
        ];
    }

    /** @param array<string, mixed> $payload @return array{key: string, hash: string}|null */
    public static function idempotency(Request $request, array $payload): ?array
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return null;
        }
        if (!is_string($key) || preg_match('/\A[\x21-\x7E]{1,128}\z/', $key) !== 1) {
            throw SalesProblems::invalidInput();
        }

        return ['key' => $key, 'hash' => CrmJsonDecoder::digest($payload)];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public static function presentBankDetails(array $record): array
    {
        $bank = array_intersect_key($record, array_flip(self::BANK_FIELDS));

        return array_diff_key($record, $bank) + ['bank_account' => $bank];
    }

    /** @param array<string, string> $rules @return array<string, mixed> */
    private static function validated(Request $request, array $rules): array
    {
        if (!$request->isJson()) {
            throw SalesProblems::fromCode('invalid_content_type', 415, 'CRM writes require JSON.');
        }
        $input = CrmJsonDecoder::decode($request->getContent());
        $validator = Validator::make($input, $rules);
        if (array_diff_key($input, $rules) !== [] || $validator->fails()) {
            throw SalesProblems::invalidInput();
        }

        return $validator->validated();
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private static function normalize(array $input): array
    {
        try {
            self::assertCleanStrings($input);
            foreach ($input as $field => $value) {
                if ($value !== null) {
                    $input[$field] = match ($field) {
                        'inn' => (new Inn($value))->value,
                        'ogrn' => (new Ogrn($value))->value,
                        'kpp' => (new Kpp($value))->value,
                        'primary_phone' => ChannelNormalizer::phone($value),
                        'primary_email' => ChannelNormalizer::email($value),
                        'legal_address', 'actual_address', 'postal_address' => (new FiasAddress($value))->data,
                        'domain_root' => self::domain($value),
                        default => $value,
                    };
                }
            }
        } catch (InvalidArgumentException) {
            throw SalesProblems::invalidInput();
        }

        return $input;
    }

    /** @param array<string|int, mixed> $values */
    private static function assertCleanStrings(array $values): void
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                self::assertCleanStrings($value);
            } elseif (is_string($value) && (str_contains($value, "\0") || trim($value) === '')) {
                throw SalesProblems::invalidInput();
            }
        }
    }

    private static function domain(string $value): string
    {
        $value = strtolower(rtrim(trim($value), '.'));
        if (!str_contains($value, '.') || filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($value, FILTER_VALIDATE_IP) !== false) {
            throw SalesProblems::invalidInput();
        }

        return $value;
    }
}
