<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffPolicy;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\TestCase;

final class CollaborationTariffPolicyTest extends TestCase
{
    public function testSignedPlanDowngradeWithoutAnExplicitKillSwitch(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $directory = sys_get_temp_dir().'/p53-tariff-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $account = FilesTestScope::COMPANY;
            $jcs = new JcsCanonicalizer();
            file_put_contents($directory.'/keys.json', json_encode(['keys' => ['central-test' => [
                'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
            ]]], JSON_THROW_ON_ERROR));
            $issued = time() - 10;
            $claims = [
                'account_id' => $account, 'policy_epoch' => 7, 'schema_version' => 1,
                'key_id' => 'central-test', 'signing_alg' => 'Ed25519',
                'features' => ['vaulter.collab' => false],
                'issued_at' => gmdate(DATE_ATOM, $issued), 'expires_at' => gmdate(DATE_ATOM, $issued + 300),
            ];
            $payload = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
            $claims['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
                'flexcrm:entitlement_snapshot:v1:'.$payload, sodium_crypto_sign_secretkey($keys),
            ));
            $envelope = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
            $tampered = str_replace('"vaulter.collab":false', '"vaulter.collab":true', $envelope);

            $connection = $this->createMock(Connection::class);
            $connection->expects($this->exactly(3))->method('__call')->with('mget', [[
                'ent:epoch:v1:'.$account, 'ent:kill:v1:'.$account.':vaulter.collab', 'ent:snap:v1:'.$account,
            ]])->willReturnOnConsecutiveCalls(['7', false, $envelope], ['7', false, $tampered], ['8', false, $envelope]);
            $redis = $this->createStub(Factory::class);
            $redis->method('connection')->willReturn($connection);
            $policy = new CollaborationTariffPolicy($redis, $jcs, new FileSecrets($directory));
            self::assertSame(['epoch' => 7, 'allowed' => false], $policy->current($account));
            self::assertNull($policy->current($account));
            self::assertNull($policy->current($account));
        } finally {
            unlink($directory.'/keys.json');
            rmdir($directory);
        }
    }
}
