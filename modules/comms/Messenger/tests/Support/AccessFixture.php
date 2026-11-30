<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Support;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final class AccessFixture
{
    public const string ACCOUNT = '00000000-0000-7000-8000-000000000001';
    public const string ACTOR = '00000000-0000-7000-8000-000000000002';
    public const string RECIPIENT = '00000000-0000-7000-8000-000000000003';
    public const string COMPANY_A = '00000000-0000-7000-8000-000000000004';
    public const string COMPANY_B = '00000000-0000-7000-8000-000000000005';
    public const string ROLE = '00000000-0000-7000-8000-000000000006';
    public const string CHANNEL = '00000000-0000-7000-8000-000000000007';
    public const string MESSAGE = '00000000-0000-7000-8000-000000000008';
    public const string ATTACHMENT = '00000000-0000-7000-8000-000000000009';

    public static function access(bool $holding = false, ?bool $crossCompanyDirectEnabled = null): MessengerAccess
    {
        return new MessengerAccess(new ScopeContext(
            'flexcrm', self::ACCOUNT, 'incarnation', self::COMPANY_A,
            $holding ? ScopeMode::HoldingAll : ScopeMode::Scoped, $holding ? [self::COMPANY_A, self::COMPANY_B] : [self::COMPANY_A],
            self::ACTOR, self::ROLE, SchemaSearchPath::from(['comms', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation('tenant:fixture', 'incarnation', '1'),
        ), $crossCompanyDirectEnabled ?? $holding, ['comms.messenger.enabled', 'comms.voice_messages.enabled']);
    }
}
