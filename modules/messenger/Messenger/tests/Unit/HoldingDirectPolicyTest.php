<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Messenger\Application\Actions\OpenDirectChannelHandler;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory;
use FlexCrm\Modules\Messenger\Application\Services\ChannelPolicy;
use FlexCrm\Modules\Messenger\Domain\CompanyDirectId;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class HoldingDirectPolicyTest extends TestCase
{
    public function testTheCompanyDirectIdIsOrderIndependentAndCompanyScoped(): void
    {
        $id = CompanyDirectId::forParticipants(Fixture::COMPANY_A, Fixture::ACTOR, Fixture::RECIPIENT);
        self::assertSame(5, Uuid::fromString($id)->getVersion());
        self::assertSame($id, CompanyDirectId::forParticipants(Fixture::COMPANY_A, Fixture::RECIPIENT, Fixture::ACTOR));
        self::assertNotSame($id, CompanyDirectId::forParticipants(Fixture::COMPANY_B, Fixture::ACTOR, Fixture::RECIPIENT));
    }

    public function testDisabledCrossCompanyDirectIsRejectedBeforeSql(): void
    {
        $directory = $this->createStub(RecipientDirectory::class);
        $directory->method('companies')->willReturn([Fixture::COMPANY_B]);
        $transactions = $this->createMock(MessengerTransaction::class);
        $transactions->expects($this->never())->method('run');
        $handler = new OpenDirectChannelHandler(
            $directory, $transactions, $this->createStub(ChannelRepository::class), $this->createStub(ChatGateway::class),
        );

        try {
            $handler->handle(Fixture::access(), Fixture::RECIPIENT);
            self::fail('A disabled cross-company DM was accepted.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('messenger.cross_company_dm_disabled', $problem->errorCode);
        }
    }

    #[DataProvider('holdingDirectScopes')]
    public function testHoldingDirectUsesTheNativeChannelAndRecordsItsScope(bool $holding, string $recipientCompany): void
    {
        $directory = $this->createStub(RecipientDirectory::class);
        $directory->method('companies')->willReturn([$recipientCompany]);
        $transactions = $this->createStub(MessengerTransaction::class);
        $transactions->method('run')->willReturnCallback(static fn ($scope, Closure $work) => $work());
        $gateway = $this->createMock(ChatGateway::class);
        $gateway->expects($this->once())->method('openDirect')->with(Fixture::ACTOR, Fixture::RECIPIENT)->willReturn(Fixture::CHANNEL);
        $channels = $this->createMock(ChannelRepository::class);
        $channels->expects($this->once())->method('register')->with(Fixture::CHANNEL, null, 'holding_dm', 'direct', Fixture::ACTOR);
        $channels->method('forMember')->willReturn(['id' => Fixture::CHANNEL]);

        $handler = new OpenDirectChannelHandler($directory, $transactions, $channels, $gateway);
        self::assertSame(['id' => Fixture::CHANNEL], $handler->handle(
            Fixture::access(holding: $holding, crossCompanyDirectEnabled: true), Fixture::RECIPIENT,
        ));
    }

    public static function holdingDirectScopes(): iterable
    {
        yield 'holding all' => [true, Fixture::COMPANY_B];
        yield 'scoped same company' => [false, Fixture::COMPANY_A];
        yield 'scoped cross company' => [false, Fixture::COMPANY_B];
    }

    public function testScopedMemberCanWriteToAnOpenHoldingDirect(): void
    {
        $channel = ['company_id' => null, 'visibility_scope' => 'holding_dm', 'is_frozen' => false];
        $channels = $this->createMock(ChannelRepository::class);
        $channels->method('forMember')->willReturn($channel);
        $channels->expects($this->once())->method('lock')->with(Fixture::CHANNEL);

        self::assertSame($channel, (new ChannelPolicy($channels))->authorize(
            Fixture::access(crossCompanyDirectEnabled: true), Fixture::CHANNEL, write: true,
        ));
    }

    public function testFrozenHoldingChannelCannotBeWrittenAfterReenable(): void
    {
        $channels = $this->createStub(ChannelRepository::class);
        $channels->method('forMember')->willReturn(['company_id' => null, 'visibility_scope' => 'holding_dm', 'is_frozen' => true]);
        $policy = new ChannelPolicy($channels);
        self::assertTrue($policy->authorize(Fixture::access(holding: true), Fixture::CHANNEL)['is_frozen']);
        $this->expectExceptionMessage('Channel is frozen or archived.');
        $policy->authorize(Fixture::access(holding: true), Fixture::CHANNEL, write: true);
    }
}
