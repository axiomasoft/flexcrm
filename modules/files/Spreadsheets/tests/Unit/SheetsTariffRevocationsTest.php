<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexCrm\Modules\Spreadsheets\Presentation\Console\SyncSpreadsheetsTariffCommand;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use Illuminate\Container\Container;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class SheetsTariffRevocationsTest extends TestCase
{
    public function testSheetsOnlyDowngradeBumpsGlobalVersionAndPublishesAfterCommit(): void
    {
        $account = '018f6543-7b11-7b58-a32e-45c5e1b4f51a';
        $company = '018f6543-7b11-7b58-a32e-45c5e1b4f51b';
        $jcs = new JcsCanonicalizer();
        $signingKeys = sodium_crypto_sign_keypair();
        $keyDirectory = sys_get_temp_dir().'/p54-tariff-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($keyDirectory, 0700));
        try {
            file_put_contents($keyDirectory.'/keys.json', json_encode(['keys' => ['central-test' => [
                'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($signingKeys)),
            ]]], JSON_THROW_ON_ERROR));
            $issued = time() - 10;
            $claims = [
                'account_id' => $account, 'policy_epoch' => 7, 'schema_version' => 1,
                'key_id' => 'central-test', 'signing_alg' => 'Ed25519',
                'features' => ['vaulter.collab' => true, 'vaulter.sheets' => false],
                'issued_at' => gmdate(DATE_ATOM, $issued), 'expires_at' => gmdate(DATE_ATOM, $issued + 300),
            ];
            $payload = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
            $claims['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
                'flexcrm:entitlement_snapshot:v1:'.$payload, sodium_crypto_sign_secretkey($signingKeys),
            ));
            $envelope = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
            $central = $this->createMock(RedisConnection::class);
            $central->expects(self::once())->method('__call')->with('mget', [[
                'ent:epoch:v1:'.$account, 'ent:kill:v1:'.$account.':vaulter.sheets', 'ent:snap:v1:'.$account,
            ]])->willReturn(['7', false, $envelope]);
            $redis = $this->createStub(Factory::class);
            $redis->method('connection')->willReturn($central);

            $database = $this->createStub(DatabaseManager::class);
            $db = $this->createMock(Connection::class);
            $database->method('connection')->willReturn($db);
            $db->expects(self::once())->method('getConfig')->with('username')->willReturn('office_files_worker');
            $inTransaction = false;
            $db->method('transactionLevel')->willReturnCallback(static function () use (&$inTransaction): int {
                return (int) $inTransaction;
            });
            $db->expects(self::once())->method('transaction')->willReturnCallback(function (\Closure $callback) use (&$inTransaction, $db): array {
                $inTransaction = true;
                try {
                    return $callback($db);
                } finally {
                    $inTransaction = false;
                }
            });
            $db->expects(self::exactly(2))->method('select')->willReturnCallback(
                function (string $sql, array $bindings) use ($account, $company, &$inTransaction): array {
                    if ($sql === 'SELECT files.collab_tariff_accounts() AS account_id') {
                        self::assertFalse($inTransaction);

                        return [(object) ['account_id' => $account]];
                    }
                    self::assertTrue($inTransaction);
                    self::assertSame('SELECT * FROM files.collab_apply_tariff_epoch(?::uuid, ?::bigint)', $sql);
                    self::assertSame([$account, 7], $bindings);

                    return [(object) ['company_id' => $company, 'permission_version' => 2]];
                },
            );
            $control = $this->createMock(ControlPublisher::class);
            $control->expects(self::once())->method('publish')->willReturnCallback(
                function (PermissionChanged $change) use ($company, &$inTransaction): void {
                    self::assertFalse($inTransaction);
                    self::assertSame(2, $change->version);
                    self::assertSame(['v' => 1, 'tenant_id' => $company, 'scope' => 'global', 'drive_id' => null], $change->controlFrame());
                },
            );
            $versions = $this->createMock(PermissionVersionsRepository::class);
            $versions->expects(self::once())->method('acknowledge');
            $container = new class extends Container {
                public function runningUnitTests(): bool
                {
                    return true;
                }
            };
            $container->instance(DatabaseManager::class, $database);
            $container->instance(Factory::class, $redis);
            $container->instance(SignedSheetEntitlements::class, new SignedSheetEntitlements($redis, $jcs, new FileSecrets($keyDirectory)));
            $container->instance(FourVectorPermissionVersionService::class, new FourVectorPermissionVersionService($versions, $control));

            $command = new SyncSpreadsheetsTariffCommand();
            $command->setLaravel($container);
            self::assertSame(0, $command->run(new ArrayInput([]), new BufferedOutput()));
        } finally {
            unlink($keyDirectory.'/keys.json');
            rmdir($keyDirectory);
        }
    }
}
