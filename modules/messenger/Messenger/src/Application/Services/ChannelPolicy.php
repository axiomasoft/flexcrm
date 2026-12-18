<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\ReadProjectWriteScopeClient;

final readonly class ChannelPolicy
{
    public function __construct(
        private ChannelRepository $channels,
        private ?MessengerTransaction $transactions = null,
        private ?ReadProjectWriteScopeClient $projects = null,
    ) {}

    /**
     * Each authenticated operation owns its grant. Only the local continuation runs under the final lock.
     *
     * @template T
     * @param Closure(array<string, mixed>):T $work
     * @return T
     */
    public function withChannel(MessengerAccess $access, string $channel, Closure $work, bool $write = false, bool $resolve = false, ?string $action = null, ?array $member = null): mixed
    {
        $access->require('comms.messenger.enabled');
        if ($action !== null) {
            $access->require('messenger.channel.read');
            $access->require(self::actionPermission($action));
            $write = true;
        }
        $tx = $this->transactions ?? throw self::denied();
        $deadline = $this->budget($access);
        [$candidate, $ordinary] = $tx->run($access->scope, function () use ($access, $channel, $work, $write): array {
            $row = $this->channels->candidate($channel, $access->actorId) ?? throw self::denied();
            if ($row['project_id'] === null) {
                $current = $this->channels->candidate($channel, $access->actorId, lock: true) ?? throw self::denied();
                if ($write) {
                    $this->assertWritable($access, $current);
                }
                return [null, $work($current)];
            }

            return [$row, null];
        });
        if ($candidate === null) {
            return $ordinary;
        }

        $grant = $this->projectDecision($access, $candidate, $deadline, $write, $resolve, $action, $member);

        return $tx->run($access->scope, function () use ($access, $candidate, $grant, $deadline, $work, $write) {
            $row = $this->recheck($access, $candidate, $grant, $deadline, $write);
            $result = $work($row);
            if (!$deadline->remainingMs()) {
                throw self::denied();
            }

            return $result;
        });
    }

    /** @param list<array<string, mixed>> $candidates @return list<array<string, mixed>> */
    public function readableChannels(MessengerAccess $access, array $candidates): array
    {
        $projects = array_filter($candidates, static fn ($row) => $row['project_id'] !== null);
        if ($projects === []) {
            return $candidates;
        }

        $deadline = $this->budget($access);
        $grants = [];
        foreach ($projects as $index => $candidate) {
            try {
                $grants[$index] = $this->projectDecision($access, $candidate, $deadline, false, false);
            } catch (DomainProblem) {
                // A hidden or unavailable project must not suppress ordinary conversations.
            }
        }
        $tx = $this->transactions ?? throw self::denied();

        return $tx->run($access->scope, function () use ($access, $candidates, $grants, $deadline): array {
            $items = [];
            foreach ($candidates as $index => $candidate) {
                if ($candidate['project_id'] === null) {
                    $row = $this->channels->forMember($candidate['id'], $access->actorId);
                    if ($row !== null) {
                        $items[] = $row;
                    }
                } elseif (isset($grants[$index])) {
                    try {
                        $items[] = $this->recheck($access, $candidate, $grants[$index], $deadline, false);
                    } catch (DomainProblem $error) {
                        if ($error->httpStatus() !== 403) {
                            throw $error;
                        }
                    }
                }
            }

            return $items;
        });
    }

    private function budget(MessengerAccess $access): WireDeadlineBudget
    {
        $ttl = min($access->scope->statementTimeoutMs ?? 2000, 2000);
        $issued = $access->wireClaims['issued_at_unix_ms'] ?? null;
        if (is_int($issued)) {
            $ttl -= max(0, (int) (microtime(true) * 1000) - $issued);
        }

        return WireDeadlineBudget::start(max(0, $ttl));
    }

    private function projectDecision(MessengerAccess $access, array $candidate, WireDeadlineBudget $deadline, bool $write, bool $resolve, ?string $action = null, ?array $member = null): array
    {
        $access->require($action !== null ? self::actionPermission($action) : ($write ? 'messenger.message.post_internal' : 'messenger.channel.read'));
        if ($this->projects === null || $access->companyId !== $candidate['company_id'] || ($write && self::frozen($candidate))) {
            throw self::denied();
        }
        if ($action !== null) {
            $read = $this->projects->decision($access, $candidate['project_id'], $candidate['id'], false, $deadline);
            if (!$read['allowed']) {
                throw self::denied();
            }
            $grant = $this->projects->decision($access, $candidate['project_id'], $candidate['id'], true, $deadline,
                $read['epoch'], 'project.channel.'.$action, $member);
            if ($grant['version'] !== $read['version']) {
                throw self::denied();
            }
        } else {
            $grant = $this->projects->decision($access, $candidate['project_id'], $candidate['id'], $write, $deadline);
        }
        if (!$grant['allowed']) {
            throw self::denied();
        }
        $grant['writable'] = $write;
        if ($resolve && !self::frozen($candidate) && in_array('messenger.message.post_internal', $access->capabilities, true)) {
            $send = $this->projects->decision($access, $candidate['project_id'], $candidate['id'], true, $deadline, $grant['epoch']);
            if ($send['version'] !== $grant['version']) {
                throw self::denied();
            }
            $grant['writable'] = $send['allowed'];
        }

        $grant['actions'] = [];
        if ($resolve && !self::frozen($candidate)) {
            foreach (['edit', 'delete', 'react'] as $name) {
                if (!in_array(self::actionPermission($name), $access->capabilities, true)) {
                    continue;
                }
                $decision = $this->projects->decision($access, $candidate['project_id'], $candidate['id'], true, $deadline,
                    $grant['epoch'], 'project.channel.'.$name);
                if ($decision['version'] !== $grant['version']) {
                    throw self::denied();
                }
                if ($decision['allowed']) {
                    $grant['actions'][] = $name;
                }
            }
        }
        return $grant;
    }

    private function recheck(MessengerAccess $access, array $candidate, array $grant, WireDeadlineBudget $deadline, bool $write): array
    {
        $row = $this->channels->candidate($candidate['id'], $access->actorId, lock: true) ?? throw self::denied();
        foreach (['company_id', 'project_id', 'id', 'membership_id', 'membership_revision', 'acl_version'] as $field) {
            if ($candidate[$field] !== $row[$field]) {
                throw self::denied();
            }
        }
        if (($write && self::frozen($row))
            || $grant['epoch'] < ($this->channels->projectEpoch($row['project_id'], $row['id']) ?? 0)
            || !$deadline->remainingMs()) {
            throw self::denied();
        }

        return $row + ['project_writable' => $grant['writable'] && !self::frozen($row), 'project_actions' => self::frozen($row) ? [] : $grant['actions']];
    }

    private static function actionPermission(string $action): string
    {
        return match ($action) {
            'edit' => 'messenger.message.edit',
            'delete' => 'messenger.message.delete',
            'react' => 'messenger.message.react',
            'membership' => 'messenger.channel.membership',
            default => throw self::denied(),
        };
    }

    private function assertWritable(MessengerAccess $access, array $row): void
    {
        if (($row['company_id'] !== null && $row['company_id'] !== $access->companyId)
            || ($row['visibility_scope'] === 'holding_dm' && !$access->crossCompanyDirectEnabled)
            || self::frozen($row)) {
            throw self::denied();
        }
    }

    private static function frozen(array $row): bool
    {
        return $row['is_frozen'] || $row['chatom_frozen'] || $row['archived_at'] !== null || $row['locked_at'] !== null;
    }

    private static function denied(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
    }

    /** @return array<string, mixed> */
    public function authorize(MessengerAccess $access, string $channelId, bool $write = false): array
    {
        $access->require('comms.messenger.enabled');
        $channel = $this->channels->forMember($channelId, $access->actorId);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }

        if ($write) {
            if ($channel['company_id'] !== null && $channel['company_id'] !== $access->companyId) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
            }

            $this->channels->lock($channelId);
            $channel = $this->channels->forMember($channelId, $access->actorId)
                ?? throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }

        if ($write && $channel['visibility_scope'] === 'holding_dm' && !$access->crossCompanyDirectEnabled) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.cross_company_dm_disabled', 'Cross-company direct messaging is disabled.');
        }

        if ($write && ($channel['is_frozen'] || ($channel['archived_at'] ?? null) !== null || ($channel['locked_at'] ?? null) !== null)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_frozen', 'Channel is frozen or archived.');
        }

        return $channel;
    }
}
