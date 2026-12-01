<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Realtime;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use InvalidArgumentException;
use LogicException;

final readonly class FlexCrmChannelNamer implements ChannelNamer, RealtimeChannelNames
{
    private const array SPACES = ['messenger' => 'msg', 'entity_discussions' => 'ent', 'omnichannel' => 'omni'];
    private const string ACCOUNT_TYPES = 'user|company|dept|group|ai\.session|webchat';
    private const string ID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    /** @param Closure(string, string): ?int $liveVersion */
    public function __construct(private TenantContext $tenants, private Closure $liveVersion) {}

    public function channel(SpaceId $space, string $channelId): string
    {
        $key = self::SPACES[$space->value] ?? $space->value;
        $version = ($this->liveVersion)($key, $channelId) ?? throw new LogicException('Missing channel ACL version.');

        return $this->versioned($this->account(), $key, $channelId, $version);
    }

    public function presence(SpaceId $space, string $channelId): string
    {
        if (in_array($space->value, ['omni', 'omnichannel'], true)) {
            throw new InvalidArgumentException('Presence is unavailable in omnichannel.');
        }

        return $this->channel($space, $channelId);
    }

    public function user(ActorRef $actor): string
    {
        if ($actor->type !== ActorRef::USER) {
            throw new InvalidArgumentException('A user actor is required.');
        }

        return $this->accountChannel($this->account(), 'user', $actor->id);
    }

    public function versioned(string $account, string $space, string $id, int $version): string
    {
        if (!in_array($space, self::SPACES, true) || $version < 1) {
            throw new InvalidArgumentException('Invalid versioned channel.');
        }

        return 'chatom.tenant.'.self::accountHex($account).'.'.$space.'.'.self::id($id).'.v'.$version;
    }

    public function accountChannel(string $account, string $type, string $id): string
    {
        if (preg_match('/\A(?:'.self::ACCOUNT_TYPES.')\z/', $type) !== 1) {
            throw new InvalidArgumentException('Invalid account channel.');
        }

        return 'acc.'.self::accountHex($account).'.'.$type.'.'.self::id($id);
    }

    public function parse(string $name): ?array
    {
        if (preg_match('/\A(private|presence)-chatom\.tenant\.([0-9a-f]{32})\.(msg|ent|omni)\.('.self::ID.')\.v([1-9][0-9]{0,18})\z/', $name, $parts)) {
            $version = filter_var($parts[5], FILTER_VALIDATE_INT);
            if ($version === false || ($parts[1] === 'presence' && $parts[3] === 'omni')) {
                return null;
            }

            return ['account' => $parts[2], 'type' => $parts[3], 'id' => $parts[4], 'version' => $version, 'presence' => $parts[1] === 'presence'];
        }
        if (preg_match('/\A(private|presence)-acc\.([0-9a-f]{32})\.('.self::ACCOUNT_TYPES.')\.('.self::ID.')\z/', $name, $parts)
            && ($parts[1] === 'private' || $parts[3] === 'company')) {
            return ['account' => $parts[2], 'type' => $parts[3], 'id' => $parts[4], 'version' => null, 'presence' => $parts[1] === 'presence'];
        }

        return null;
    }

    private function account(): string
    {
        return $this->tenants->current()?->value ?? throw new LogicException('Missing tenant identity.');
    }

    private static function accountHex(string $value): string
    {
        if (preg_match('/\A'.self::ID.'\z/', $value) === 1) {
            return str_replace('-', '', $value);
        }
        if (preg_match('/\A[0-9a-f]{32}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid tenant identity.');
        }

        return $value;
    }

    private static function id(string $id): string
    {
        if (preg_match('/\A'.self::ID.'\z/', $id) !== 1) {
            throw new InvalidArgumentException('Invalid channel resource ID.');
        }

        return $id;
    }
}
