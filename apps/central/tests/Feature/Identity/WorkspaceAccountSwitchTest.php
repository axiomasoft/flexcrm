<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Identity;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity\IdentityFeatureHarness;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/GlobalIdentity/IdentityInvariantsH1H4Test.php';

final class WorkspaceAccountSwitchTest extends TestCase
{
    public function testSessionSelectsAnAccountButCannotTransferItsCompanyRoleOrAssertion(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $actor = $fixture->identity();
            $first = $fixture->account($actor, 'north');
            $second = $fixture->account($actor, 'south');
            self::assertSame($actor, $fixture->login()['identity_id']);

            $switch = static fn (array $scope, string $key) => $fixture->call('POST', '/api/v1/auth/switch-account', [
                'account_id' => $scope['account'], 'company_id' => $scope['company'],
            ], ['Idempotency-Key' => $key]);
            $selected = $switch($first, 'select-first');
            self::assertSame(200, $selected->getStatusCode());
            $this->assertSession($fixture, $first);
            $assertion = $fixture->body($selected)['assertion'];
            $replay = $switch($first, 'select-first');
            self::assertSame(200, $replay->getStatusCode());
            self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'));
            self::assertTrue(hash_equals($assertion, $fixture->body($replay)['assertion']));

            $prove = static fn (array $scope) => $fixture->call('GET', '/api/v1/auth/me', headers: [
                'Authorization' => 'Bearer '.$assertion, 'X-Account-Id' => $scope['account'],
                'FlexCrm-Company-Id' => $scope['company'], 'FlexCrm-Active-Role' => UuidV7::generate(),
            ], spa: false);
            $proof = $prove($first);
            self::assertSame(200, $proof->getStatusCode());
            $profile = $fixture->body($proof);
            self::assertSame($first['account'], $profile['account_id']);
            self::assertNull($profile['company_id']);
            self::assertNull($profile['active_role_id']);

            $wrong = $switch(['account' => $second['account'], 'company' => $first['company']], 'wrong-company');
            self::assertSame(403, $wrong->getStatusCode());
            self::assertSame('identity.company_scope_unverified', $fixture->body($wrong)['error_code']);
            $role = $fixture->call('POST', '/api/v1/auth/switch-role', ['active_role_id' => UuidV7::generate()]);
            self::assertSame(403, $role->getStatusCode());
            self::assertSame('tenant_role_switch_required', $fixture->body($role)['error_code']);
            $conflict = $switch($second, 'select-first');
            self::assertSame(409, $conflict->getStatusCode());
            self::assertSame('identity.idempotency_payload_mismatch', $fixture->body($conflict)['error_code']);
            foreach ([$wrong, $role, $conflict] as $rejected) {
                self::assertArrayNotHasKey('assertion', $fixture->body($rejected));
            }
            $this->assertSession($fixture, $first);

            self::assertSame(200, $switch($second, 'select-second')->getStatusCode());
            $this->assertSession($fixture, $second);
            $foreign = $prove($second);
            self::assertSame(401, $foreign->getStatusCode());
            self::assertSame('identity.invalid_assertion', $fixture->body($foreign)['error_code']);
            self::assertArrayNotHasKey('account_id', $fixture->body($foreign));
            self::assertSame(200, $switch($first, 'return-to-first')->getStatusCode());
            $this->assertSession($fixture, $first);
        });
    }

    private function assertSession(IdentityFeatureHarness $fixture, array $expected): void
    {
        $response = $fixture->call('GET', '/api/v1/auth/me');
        self::assertSame(200, $response->getStatusCode());
        $session = $fixture->body($response);
        self::assertSame($expected['account'], $session['account_id']);
        self::assertSame($expected['company'], $session['company_id']);
        self::assertNull($session['active_role_id']);
    }
}
