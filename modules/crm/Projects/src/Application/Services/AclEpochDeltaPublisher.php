<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;

/**
 * Publishes compact Principal-Group URN membership/department deltas to Redis `acl:principal:sync`
 * strictly outside open PostgreSQL transactions (`S04`, `CF-16`, `< 200ms` WS epoch fence).
 */
final class AclEpochDeltaPublisher
{
    public const string REDIS_CHANNEL = 'acl:principal:sync';

    /** @var list<Closure(): void> */
    private array $deferred = [];

    private readonly JcsCanonicalizer $jcs;

    /**
     * @param (Closure(string, string): void)|null $redisPublish `fn(string $channel, string $canonicalPayload): void`
     * @param (Closure(Closure(): void, Closure(Closure(): void): void): void)|null $afterCommitScheduler
     */
    public function __construct(
        private readonly ?Closure $redisPublish = null,
        private readonly ?Closure $afterCommitScheduler = null,
        ?JcsCanonicalizer $jcs = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * @param array{
     *     account_id: string,
     *     company_id: string,
     *     project_id: string,
     *     acl_epoch: int,
     *     previous_acl_epoch: int,
     *     principal_urn: string,
     *     mutation: string,
     *     subject_user_id?: ?string,
     *     dept_path?: ?string,
     *     include_subdepartments?: ?bool
     * } $delta
     */
    public function publishDelta(array $delta): string
    {
        $rawJson = json_encode($delta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $canonical = $this->jcs->canonicalize($rawJson, true);

        if ($this->redisPublish === null) {
            return $canonical;
        }

        $publish = function () use ($canonical): void {
            ($this->redisPublish)(self::REDIS_CHANNEL, $canonical);
        };

        if ($this->afterCommitScheduler !== null) {
            ($this->afterCommitScheduler)(
                $publish,
                function (Closure $cb): void {
                    $this->deferred[] = $cb;
                },
            );
        } else {
            $publish();
        }

        return $canonical;
    }

    public function flushDeferred(): int
    {
        $pending = $this->deferred;
        $this->deferred = [];
        $count = 0;

        foreach ($pending as $cb) {
            $cb();
            ++$count;
        }

        return $count;
    }
}
