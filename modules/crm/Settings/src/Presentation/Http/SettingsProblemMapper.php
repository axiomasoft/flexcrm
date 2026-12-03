<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Throwable;

/**
 * Canonical `DomainProblem` mapper and factory for `Settings` (`ADR-N04`, `ADR-N13`).
 * Guarantees zero secret values leak into `detail` or `context`.
 */
final readonly class SettingsProblemMapper
{
    public const string UNKNOWN_KEY = 'settings.unknown_key';

    public const string SCOPE_NOT_ALLOWED = 'settings.scope_not_allowed';

    public const string LOCKED_BY_PARENT = 'settings.locked_by_parent';

    public const string SCHEMA_VALIDATION_FAILED = 'settings.schema_validation_failed';

    public const string VERSION_CONFLICT = 'settings.version_conflict';

    public const string SECRET_AUTH_FAILED = 'settings.secret_auth_failed';

    #[\NoDiscard]
    public static function unknownKey(string $settingKey): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: self::UNKNOWN_KEY,
            detail: sprintf('Unknown setting key "%s".', $settingKey),
            context: ['setting_key' => $settingKey],
        );
    }

    #[\NoDiscard]
    public static function scopeNotAllowed(string $settingKey, string $scopeLevel): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: self::SCOPE_NOT_ALLOWED,
            detail: sprintf('Setting "%s" cannot be overridden at scope "%s".', $settingKey, $scopeLevel),
            context: [
                'setting_key' => $settingKey,
                'requested_scope' => $scopeLevel,
            ],
        );
    }

    #[\NoDiscard]
    public static function lockedByParent(string $settingKey, string $lockedByScope, string $requestedScope): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: self::LOCKED_BY_PARENT,
            detail: sprintf(
                'Setting "%s" is locked by parent scope "%s" and cannot be overridden at "%s".',
                $settingKey,
                $lockedByScope,
                $requestedScope,
            ),
            context: [
                'setting_key' => $settingKey,
                'locked_by_scope' => $lockedByScope,
                'requested_scope' => $requestedScope,
            ],
        );
    }

    /**
     * @param list<FieldViolation> $violations
     */
    #[\NoDiscard]
    public static function schemaValidationFailed(string $settingKey, array $violations): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: self::SCHEMA_VALIDATION_FAILED,
            detail: sprintf('Value for setting "%s" failed JSON Schema Draft 2020-12 validation.', $settingKey),
            context: ['setting_key' => $settingKey],
            violations: $violations,
        );
    }

    #[\NoDiscard]
    public static function versionConflict(string $settingKey, int $expectedVersion): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: self::VERSION_CONFLICT,
            detail: sprintf('Optimistic concurrency conflict on setting "%s" (expected version %d).', $settingKey, $expectedVersion),
            context: [
                'setting_key' => $settingKey,
                'expected_version' => $expectedVersion,
            ],
        );
    }

    #[\NoDiscard]
    public static function secretAuthFailed(string $settingKey, string $scopeLevel, ?Throwable $previous = null): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: self::SECRET_AUTH_FAILED,
            detail: 'Secret setting authentication failed.',
            context: [
                'setting_key' => $settingKey,
                'scope_level' => $scopeLevel,
            ],
            previous: $previous,
        );
    }

    #[\NoDiscard]
    public function map(Throwable $throwable): DomainProblem
    {
        if ($throwable instanceof DomainProblem) {
            return $throwable;
        }

        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'settings.internal_error',
            detail: 'An unexpected error occurred while processing settings operation.',
            previous: $throwable,
        );
    }

    /**
     * Projects a `DomainProblem` into an RFC 9457 Problem Details payload.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRfc9457Array(DomainProblem $problem): array
    {
        return [
            'type' => $problem->problemType('urn:flexcrm:error:'),
            'status' => $problem->httpStatus(),
            'error_code' => $problem->errorCode,
            'detail' => $problem->getMessage(),
            'retryable' => $problem->isRetryable(),
            'context' => $problem->context,
            'violations' => array_map(
                static fn (FieldViolation $v): array => [
                    'pointer' => $v->pointer,
                    'code' => $v->code,
                    'detail' => $v->detail,
                ],
                $problem->violations,
            ),
        ];
    }
}
