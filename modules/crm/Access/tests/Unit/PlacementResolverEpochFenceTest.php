<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\PlacementResolver;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use PHPUnit\Framework\TestCase;

final class PlacementResolverEpochFenceTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0001-7000-8000-000000000001';
    private const string ACTOR_ID = '0194f3a0-0003-7000-8000-000000000003';

    public function test_missing_epoch_fence_denies_without_serving_the_epoch_one_set(): void
    {
        $wroteCache = false;
        $resolver = $this->resolver(null, $wroteCache);

        try {
            (void) $resolver->resolve(self::ACCOUNT_ID, self::ACTOR_ID, null);
            self::fail('Expected a missing epoch fence to deny.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.epoch_fence_missing', $problem->errorCode);
        }

        self::assertFalse($wroteCache);

        $epochs = $this->createMock(EpochFenceRepository::class);
        $epochs->expects(self::once())
            ->method('readVector')
            ->with(self::ACCOUNT_ID, self::ACTOR_ID)
            ->willReturn(null);
        $wroteCache = false;
        $missingRow = $this->resolver($epochs, $wroteCache);

        try {
            (void) $missingRow->resolve(self::ACCOUNT_ID, self::ACTOR_ID, null);
            self::fail('Expected a missing epoch-fence row to deny.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.epoch_fence_missing', $problem->errorCode);
        }

        self::assertFalse($wroteCache);
    }

    public function test_stored_epoch_one_still_resolves_that_epoch(): void
    {
        $epochs = $this->createMock(EpochFenceRepository::class);
        $epochs->expects(self::once())
            ->method('readVector')
            ->with(self::ACCOUNT_ID, self::ACTOR_ID)
            ->willReturn([
                'rev_epoch' => 1,
                'policy_epoch' => 1,
                'role_epoch' => 1,
                'app_seat_epoch' => 1,
                'catalog_hash' => 'a1b2c3d4e5f60718',
            ]);
        $wroteCache = false;
        $resolver = $this->resolver($epochs, $wroteCache);

        $resolved = $resolver->resolve(self::ACCOUNT_ID, self::ACTOR_ID, null);

        self::assertSame(1, $resolved['role_epoch']);
        self::assertSame(1, $resolved['app_seat_epoch']);
        self::assertSame(
            PlacementResolver::cacheKey(self::ACCOUNT_ID, self::ACTOR_ID, 1, 1),
            $resolved['cache_key'],
        );
        self::assertSame(['sales.nav.deals'], array_column($resolved['placements'], 'placement_id'));
        self::assertTrue($wroteCache);
    }

    private function resolver(?EpochFenceRepository $epochs, bool &$wroteCache): PlacementResolver
    {
        return new PlacementResolver(
            registeredPlacements: [
                new AppPlacementDescriptor(
                    placementId: 'sales.nav.deals',
                    appSlug: 'sales',
                    slot: PlacementSlot::LEFT_NAV_PRIMARY,
                    surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                    title: 'Deals',
                    entrypoint: '/app/sales/deals',
                    requiredAppSlot: 'plan:base',
                ),
            ],
            epochFence: $epochs,
            cacheWriter: static function () use (&$wroteCache): void {
                $wroteCache = true;
            },
        );
    }
}
