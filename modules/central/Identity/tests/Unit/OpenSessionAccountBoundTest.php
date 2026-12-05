<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Tests\Unit;

use DateTimeImmutable;
use FlexCrm\Modules\Identity\Application\Actions\OpenSessionAction;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresMembershipRepository;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OpenSessionAccountBoundTest extends TestCase
{
    private const string IDENTITY = '0194f3a0-0004-7000-8000-000000000005';

    private const string ACCOUNT = '0194f3a0-0002-7000-8000-000000000003';

    private const string COMPANY = '0194f3a0-0003-7000-8000-000000000004';

    public function test_open_session_reads_one_account_instead_of_the_membership_list(): void
    {
        $memberships = $this->createMock(MembershipRepository::class);
        $memberships->expects($this->never())->method('listActiveAccounts');
        $memberships->expects($this->once())->method('firstActiveAccount')->with(self::IDENTITY)->willReturn((object) [
            'account_id' => self::ACCOUNT,
            'last_company_id' => self::COMPANY,
        ]);
        $created = null;
        $sessions = $this->createMock(SessionRepository::class);
        $sessions->expects($this->once())->method('ensureSpaOAuthClientId')->willReturn('0194f3a0-0006-7000-8000-000000000006');
        $sessions->expects($this->once())->method('createSession')->willReturnCallback(static function (array $attributes) use (&$created): void {
            $created = $attributes;
        });
        $sessions->expects($this->once())->method('createRefreshToken');
        $identities = $this->createMock(IdentityRepository::class);
        $identities->expects($this->once())->method('lockActiveById')->with(self::IDENTITY)->willReturn((object) [
            'global_revocation_epoch' => 4,
            'password_hash' => 'stored-hash',
            'mfa_enabled' => false,
        ]);
        $transactions = $this->createMock(TransactionManager::class);
        $transactions->expects($this->once())->method('transaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $ids = $this->createMock(IdGenerator::class);
        $ids->method('uuidV7')->willReturn('0194f3a0-0007-7000-8000-000000000007');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-05T12:00:00Z'));

        $opened = (new OpenSessionAction($transactions, $identities, $memberships, $sessions, $ids, $clock))
            ->execute(self::IDENTITY, 4, 'stored-hash', '127.0.0.1', 'spa', false);

        self::assertIsArray($created);
        self::assertSame(self::ACCOUNT, $created['active_account_id']);
        self::assertSame(self::COMPANY, $created['active_company_id']);
        self::assertSame('0194f3a0-0007-7000-8000-000000000007', $opened['session_id']);
        self::assertSame(64, strlen($opened['secret']));
    }

    public function test_open_session_leaves_the_account_empty_when_the_identity_has_no_membership(): void
    {
        $memberships = $this->createMock(MembershipRepository::class);
        $memberships->expects($this->never())->method('listActiveAccounts');
        $memberships->expects($this->once())->method('firstActiveAccount')->willReturn(null);
        $created = null;
        $sessions = $this->createMock(SessionRepository::class);
        $sessions->method('ensureSpaOAuthClientId')->willReturn('0194f3a0-0006-7000-8000-000000000006');
        $sessions->method('createSession')->willReturnCallback(static function (array $attributes) use (&$created): void {
            $created = $attributes;
        });
        $identities = $this->createMock(IdentityRepository::class);
        $identities->method('lockActiveById')->willReturn((object) [
            'global_revocation_epoch' => 1,
            'password_hash' => 'stored-hash',
            'mfa_enabled' => false,
        ]);
        $transactions = $this->createMock(TransactionManager::class);
        $transactions->method('transaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $ids = $this->createMock(IdGenerator::class);
        $ids->method('uuidV7')->willReturn('0194f3a0-0007-7000-8000-000000000007');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-05T12:00:00Z'));

        (new OpenSessionAction($transactions, $identities, $memberships, $sessions, $ids, $clock))
            ->execute(self::IDENTITY, 1, 'stored-hash', null, 'spa', false);

        self::assertIsArray($created);
        self::assertNull($created['active_account_id']);
        self::assertNull($created['active_company_id']);
    }

    public function test_first_active_account_limits_the_slug_ordered_membership_statement(): void
    {
        $connection = new class(static function (): never {
            throw new RuntimeException('The membership bound must be compiled, not executed.');
        }) extends PostgresConnection {
            /** @var list<array{query: string, bindings: list<mixed>}> */
            public array $queries = [];

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->queries[] = ['query' => $query, 'bindings' => $bindings];

                return [];
            }
        };
        $repository = (new \ReflectionClass(PostgresMembershipRepository::class))->newInstanceWithoutConstructor();
        self::assertNull($repository->firstActiveAccountOn($connection, self::IDENTITY));

        self::assertCount(1, $connection->queries);
        $log = $connection->queries;
        $sql = strtolower($log[0]['query']);
        self::assertStringContainsString('cp_identity_accounts', $sql);
        self::assertStringContainsString('cp_accounts', $sql);
        self::assertStringContainsString('cp_control_routes', $sql);
        self::assertStringContainsString('membership_status', $sql);
        self::assertStringContainsString('route_state', $sql);
        self::assertStringContainsString('deleted_at', $sql);
        self::assertStringContainsString('is null', $sql);
        self::assertStringContainsString('order by', $sql);
        self::assertStringContainsString('slug', $sql);
        self::assertStringContainsString('limit 1', $sql);
        self::assertStringNotContainsString('limit 2', $sql);
        self::assertContains(self::IDENTITY, $log[0]['bindings']);
    }
}
