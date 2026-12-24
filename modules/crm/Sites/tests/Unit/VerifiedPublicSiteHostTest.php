<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VerifiedPublicSiteHostTest extends TestCase
{
    private const array CLAIM = [
        'tenantBinding' => 'account:a', 'companyId' => 'company-a', 'siteId' => 'site-a', 'domainClaimId' => 'claim-a',
    ];

    public function testOnlyTheTrustedDomainDeterminesTheTenant(): void
    {
        $request = Request::create('https://SITE.example:8443/');
        $request->headers->set('X-Tenant-Id', 'account:b');
        $request->headers->set('X-Company-Id', 'company-b');
        $request->headers->set('X-Original-Host', 'other.example');
        $site = VerifiedPublicSiteHost::resolveFromRequest($request, ['site.example' => self::CLAIM]);
        self::assertSame('account:a', $site->tenantBinding);
        self::assertSame('company-a', $site->companyId);
    }

    public static function ambiguousHosts(): iterable
    {
        yield ['other.example', null];
        yield ['site.example:99999', null];
        yield ['site.example:443:80', null];
        yield ['site.example:bad', null];
        yield [['site.example', 'other.example'], null];
        yield ['site.example', 'site.example, other.example'];
        yield ['site.example', ['site.example', 'other.example']];
        yield ['site.example', 'other.example'];
    }

    #[DataProvider('ambiguousHosts')]
    public function testRejectsUntrustedOrAmbiguousHosts(string|array $host, string|array|null $forwarded): void
    {
        $request = Request::create('/');
        $request->headers->set('Host', $host);
        if ($forwarded !== null) {
            $request->headers->set('X-Forwarded-Host', $forwarded);
        }
        $this->expectException(DomainProblem::class);
        VerifiedPublicSiteHost::resolveFromRequest($request, ['site.example' => self::CLAIM]);
    }

    public function testMalformedClaimCannotBecomeAStringIdentity(): void
    {
        $this->expectException(DomainProblem::class);
        VerifiedPublicSiteHost::resolveFromRequest(Request::create('https://site.example/'), [
            'site.example' => ['companyId' => ['company-a']] + self::CLAIM,
        ]);
    }
}
