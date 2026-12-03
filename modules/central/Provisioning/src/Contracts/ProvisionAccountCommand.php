<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use stdClass;

final readonly class ProvisionAccountCommand
{
    public const string UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const string CODE = '/\A[a-z][a-z0-9_]{1,47}\z/';

    private function __construct(
        public string $operationId,
        public string $signupKey,
        public stdClass $owner,
        public stdClass $account,
        public stdClass $entitlements,
        public ?string $scenarioPreset,
        public bool $isSimResource,
        public string $inputHash,
        public string $canonicalJson,
    ) {}

    /** @param Closure(array): string $fingerprint */
    public static function fromCanonical(string $canonical, Closure $fingerprint): self
    {
        $data = self::shape(
            json_decode($canonical, flags: JSON_THROW_ON_ERROR),
            ['operation_id', 'signup_key', 'owner', 'account', 'entitlements', 'scenario_preset'],
            ['is_sim_resource'],
        );
        self::pattern($data->operation_id, self::UUID_V7);
        self::pattern($data->signup_key, '/\A[A-Za-z0-9][A-Za-z0-9:._-]{2,190}\z/');
        self::check(!property_exists($data, 'is_sim_resource') || is_bool($data->is_sim_resource));
        if ($data->scenario_preset !== null) {
            self::pattern($data->scenario_preset, '/\A[a-z][a-z0-9_.-]{1,63}\z/');
        }
        self::validateOwner($data->owner);
        self::validateAccount($data->account);
        self::validateEntitlements($data->entitlements);

        $inputHash = $fingerprint([
            'signup_key' => $data->signup_key, 'owner' => $data->owner,
            'account' => $data->account, 'entitlements' => $data->entitlements,
        ]);

        return new self(
            $data->operation_id, $data->signup_key, $data->owner, $data->account, $data->entitlements,
            $data->scenario_preset, $data->is_sim_resource ?? false, $inputHash, $canonical,
        );
    }

    public static function fromStored(string $canonical, string $inputHash): self
    {
        return self::fromCanonical($canonical, static fn (array $projection): string => $inputHash);
    }

    public static function problem(string $code, int $status, string $detail, bool $retryable = false, ?int $retryAfter = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'provisioning.') ? substr($normalized, strlen('provisioning.')) : $normalized;
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }
        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            504 => ProblemCategory::Timeout,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'provisioning.'.$reason,
            detail: $detail,
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
            retryAfterSeconds: $retryAfter,
        );
    }

    /** @param list<string> $required @param list<string> $optional */
    private static function shape(mixed $value, array $required, array $optional = []): stdClass
    {
        self::check($value instanceof stdClass);
        $keys = array_keys(get_object_vars($value));
        self::check(array_diff($required, $keys) === [] && array_diff($keys, [...$required, ...$optional]) === []);

        return $value;
    }

    private static function validateOwner(mixed $value): void
    {
        $owner = self::shape($value, ['email', 'full_name'], ['identity_id', 'phone', 'locale', 'timezone']);
        self::string($owner->email, 5, 254);
        self::check(filter_var($owner->email, FILTER_VALIDATE_EMAIL) !== false);
        self::string($owner->full_name, 1, 200);
        self::nullablePattern($owner->identity_id ?? null, self::UUID_V7);
        self::nullablePattern($owner->phone ?? null, '/\A\+[1-9][0-9]{7,14}\z/');
        self::pattern(self::default($owner, 'locale', 'ru-RU'), '/\A[a-z]{2}(?:-[A-Z]{2})?\z/');
        $timezone = self::default($owner, 'timezone', 'Europe/Moscow');
        self::string($timezone, 3, 64);
        self::pattern($timezone, '/\A[A-Za-z0-9_+.-]+(?:\/[A-Za-z0-9_+.-]+){0,2}\z/');
    }

    private static function validateAccount(mixed $value): void
    {
        $account = self::shape($value, ['slug', 'display_name', 'org_mode', 'initial_companies'], ['region_cell_hint', 'default_currency']);
        self::pattern($account->slug, '/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/');
        self::string($account->display_name, 1, 200);
        self::check(in_array($account->org_mode, ['single', 'holding'], true));
        self::check(in_array(self::default($account, 'default_currency', 'RUB'), ['RUB', 'USD', 'EUR', 'KZT', 'BYN'], true));
        if (property_exists($account, 'region_cell_hint')) {
            self::pattern($account->region_cell_hint, '/\A[a-z0-9][a-z0-9-]{1,62}\z/');
        }
        $companies = $account->initial_companies;
        self::check(is_array($companies) && count($companies) >= 1 && count($companies) <= ($account->org_mode === 'single' ? 1 : 50));
        foreach ($companies as $value) {
            $company = self::shape($value, ['name', 'kind'], ['code', 'parent_code', 'inn', 'kpp', 'ogrn', 'is_primary']);
            self::string($company->name, 1, 255);
            self::check(in_array($company->kind, ['legal_entity', 'sole_proprietor', 'branch', 'holding_root'], true));
            if (property_exists($company, 'code')) {
                self::pattern($company->code, self::CODE);
            }
            self::nullablePattern($company->parent_code ?? null, self::CODE);
            self::nullablePattern($company->inn ?? null, '/\A(?:[0-9]{10}|[0-9]{12})\z/');
            self::nullablePattern($company->kpp ?? null, '/\A[0-9]{9}\z/');
            self::nullablePattern($company->ogrn ?? null, '/\A(?:[0-9]{13}|[0-9]{15})\z/');
            self::check(is_bool(self::default($company, 'is_primary', false)));
        }

        // Validate parent references before persisting admission.
        self::companyOrder($account);
    }

    /** @return list<stdClass> Parents precede children. */
    public function companies(): array
    {
        return self::companyOrder($this->account);
    }

    /** @return list<stdClass> */
    private static function companyOrder(stdClass $account): array
    {
        $pending = [];
        $primary = $holdingRoots = 0;
        foreach ($account->initial_companies as $index => $company) {
            $code = $company->code ?? $index;
            self::check(!isset($pending[$code]));
            $pending[$code] = $company;
            $primary += ($company->is_primary ?? false) ? 1 : 0;
            if ($company->kind === 'holding_root') {
                self::check(($company->parent_code ?? null) === null && $account->org_mode === 'holding');
                $holdingRoots++;
            }
        }
        self::check($primary <= 1 && $holdingRoots <= 1);
        $ordered = [];
        while ($pending !== []) {
            $count = count($pending);
            foreach ($pending as $code => $company) {
                $parent = $company->parent_code ?? null;
                if ($parent === null || isset($ordered[$parent])) {
                    $ordered[$code] = $company;
                    unset($pending[$code]);
                }
            }
            self::check(count($pending) < $count);
        }

        return array_values($ordered);
    }

    private static function validateEntitlements(mixed $value): void
    {
        $entitlements = self::shape($value, ['base_plan_version', 'funding_mode', 'vertical_slots', 'quota_overrides'], ['billing_cycle', 'addon_slots']);
        self::string($entitlements->base_plan_version, 2, 120);
        self::pattern($entitlements->base_plan_version, '/\A[a-z][a-z0-9_.-]*(?:@[A-Za-z0-9_.-]+)?\z/');
        self::check(in_array($entitlements->funding_mode, ['pre_billing_stub', 'billium_ar'], true));
        self::check(in_array(self::default($entitlements, 'billing_cycle', 'monthly'), ['monthly', 'quarterly', 'annual', 'custom'], true));
        self::slots($entitlements->vertical_slots, 'app');
        self::slots(self::default($entitlements, 'addon_slots', []), 'addon');
        self::check($entitlements->quota_overrides instanceof stdClass);
        foreach ($entitlements->quota_overrides as $key => $limit) {
            self::string($key, 1, 120);
            self::pattern($key, '/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]+)+\z/');
            self::nullablePattern($limit, '/\A(?:0|[1-9][0-9]{0,37})(?:\.[0-9]{1,8})?\z/');
        }
    }

    private static function slots(mixed $slots, string $prefix): void
    {
        self::check(is_array($slots) && count($slots) <= 32);
        foreach ($slots as $slot) {
            self::string($slot, 1, 64);
            self::pattern($slot, '/\A'.$prefix.':[a-z][a-z0-9_]+\z/');
        }
        self::check(count($slots) === count(array_unique($slots)));
    }

    private static function default(stdClass $object, string $field, mixed $fallback): mixed
    {
        return property_exists($object, $field) ? $object->{$field} : $fallback;
    }

    private static function nullablePattern(mixed $value, string $pattern): void
    {
        if ($value !== null) {
            self::pattern($value, $pattern);
        }
    }

    private static function pattern(mixed $value, string $pattern): void
    {
        self::check(is_string($value) && preg_match($pattern, $value) === 1);
    }

    private static function string(mixed $value, int $min, int $max): void
    {
        self::check(is_string($value) && !str_contains($value, "\0") && trim($value) !== ''
            && mb_strlen($value, 'UTF-8') >= $min && mb_strlen($value, 'UTF-8') <= $max);
    }

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw self::problem('validation_failed', 422, 'Provisioning command does not match its schema.');
        }
    }
}
