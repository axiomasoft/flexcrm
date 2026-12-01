<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedIdGenerator;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class CreateFeedGroupAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedGroupStoragePort $groups,
        private FeedEntitlements $entitlements,
        private ?FeedIdGenerator $ids = null,
    ) {}

    public function handle(FeedAccess $access, string $name): string
    {
        $access->require('soc.group.create');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $name = trim($name);
        if ($name === '' || strlen($name) > 512) {
            throw new FeedProblem(422, 'invalid-feed-group-name');
        }
        $limit = $this->entitlements->limit($access, 'soc.groups_max');
        $id = $this->ids?->nextId() ?? self::fallbackUuidV7();
        $this->transaction->run($access->scope, fn () => $this->groups->create($access, $id, $name, $limit));

        return $id;
    }

    private static function fallbackUuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000.0);
        $rand = random_bytes(10);
        $bytes = pack('Nn', ($ms >> 16) & 0xffffffff, $ms & 0xffff).$rand;
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
