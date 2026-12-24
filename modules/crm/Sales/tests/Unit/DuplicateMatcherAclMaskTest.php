<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use Closure;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Sales\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once __DIR__.'/bootstrap.php';

final class DuplicateMatcherAclMaskTest extends TestCase
{
    public function testRestrictedHitContainsOnlyAllowedMetadata(): void
    {
        $probe = ['inn' => '7707083893', 'name' => '  Example  Company '];
        $auth = new PreparedAuthorization(
            new stdClass(), 'account', 'company', 'rep-a', 'user', 'rep-a',
            'active-role', 'sales_manager', 'session', 'assignment', 1, 1, 1, 1, 1, 1,
            'crm.company.view', ResolvedFieldPolicy::fromRules([]), dataScope: 'own', companyScopeIds: ['company'],
        );
        $access = $this->createMock(AccessPipeline::class);
        $access->expects($this->once())->method('prepare')->with(
            'crm.company.view',
            self::isArray(),
            null,
            null,
            ['filter' => $probe],
            null,
            [],
            true,
        )->willReturn($auth);
        $access->expects($this->once())->method('execute')->with($auth)->willReturnCallback(
            static fn (PreparedAuthorization $auth, Closure $work): array => $work(),
        );

        $restricted = ['id' => 'rep-b-company-id', 'inn' => '7707083893', 'name' => 'Private Name'];
        $visible = ['id' => 'visible-company-id', 'inn' => '7707083893'];
        $search = $this->createMock(DuplicateSearchRepository::class);
        $search->expects($this->once())->method('search')
            ->with(RecordType::Company, 'company', ['inn' => '7707083893', 'name' => 'example company'])
            ->willReturn([
                [
                    'record' => $restricted,
                    'score' => 80,
                    'signals' => ['inn'],
                    'owner_department_name' => 'Enterprise Sales',
                ],
                [
                    'record' => $visible,
                    'score' => 80,
                    'signals' => ['inn'],
                    'owner_department_name' => 'Midmarket Sales',
                ],
            ]);

        $visibility = $this->createMock(DuplicateVisibility::class);
        $visibility->expects($this->once())->method('visibleIds')
            ->with(RecordType::Company, [$restricted, $visible], self::callback(
                static fn (array $scope): bool => $scope['actor_id'] === 'rep-a'
                    && $scope['data_scope'] === 'own'
                    && $scope['id_readable'] === true,
            ))
            ->willReturn([$visible['id'] => true]);

        $matches = (new DuplicateMatcher($access, $search, $visibility))->match(RecordType::Company, $probe);
        self::assertSame([
            'visibility' => 'restricted',
            'match_score' => 80,
            'matched_signals' => ['inn'],
            'owner_department_name' => 'Enterprise Sales',
        ], $matches[0]);
        self::assertArrayNotHasKey('entity_id', $matches[0]);
        self::assertSame('visible', $matches[1]['visibility']);
        self::assertSame($visible['id'], $matches[1]['entity_id']);
        self::assertSame('Midmarket Sales', $matches[1]['owner_department_name']);
    }

    public function testHiddenIdFieldPolicyMarksIdUnreadableAndNormalizesChannels(): void
    {
        $probe = [
            'full_name' => '  Иван  Петров ',
            'primary_phone' => '+7 (495) 123-45-67',
            'primary_email' => ' LEAD@Example.ORG ',
        ];
        $auth = new PreparedAuthorization(
            new stdClass(), 'account', 'company', 'rep-a', 'user', 'rep-a',
            'active-role', 'auditor', 'session', 'assignment', 1, 1, 1, 1, 1, 1,
            'crm.contact.view',
            ResolvedFieldPolicy::fromRules([
                'id' => ['mode' => FieldPolicyMode::Hidden],
                'full_name' => ['mode' => FieldPolicyMode::ReadOnly],
                'primary_phone' => ['mode' => FieldPolicyMode::ReadOnly],
                'primary_email' => ['mode' => FieldPolicyMode::ReadOnly],
            ]),
            dataScope: 'company',
            companyScopeIds: ['company'],
        );
        $access = $this->createMock(AccessPipeline::class);
        $access->expects($this->once())->method('prepare')->willReturn($auth);
        $access->expects($this->once())->method('execute')->willReturnCallback(
            static fn (PreparedAuthorization $auth, Closure $work): array => $work(),
        );

        $search = $this->createMock(DuplicateSearchRepository::class);
        $search->expects($this->once())->method('search')
            ->with(RecordType::Contact, 'company', [
                'full_name' => '  Иван  Петров ',
                'primary_phone' => '+74951234567',
                'primary_email' => 'lead@example.org',
                'name' => 'иван петров',
            ])
            ->willReturn([
                [
                    'record' => ['id' => 'contact-1', 'full_name' => 'Иван Петров'],
                    'score' => 90,
                    'signals' => ['phone', 'email'],
                    'owner_department_name' => null,
                ],
            ]);

        $visibility = $this->createMock(DuplicateVisibility::class);
        $visibility->expects($this->once())->method('visibleIds')
            ->with(RecordType::Contact, self::isArray(), self::callback(
                static fn (array $scope): bool => $scope['id_readable'] === false,
            ))
            ->willReturn([]);

        $matches = (new DuplicateMatcher($access, $search, $visibility))->match(RecordType::Contact, $probe);
        self::assertSame([
            [
                'visibility' => 'restricted',
                'match_score' => 90,
                'matched_signals' => ['phone', 'email'],
                'owner_department_name' => null,
            ],
        ], $matches);
    }
}
