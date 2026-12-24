<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;

final readonly class PgPolls implements Polls
{
    public function __construct(private FeedDatabase $database) {}

    public function create(string $postId, ?string $companyId, PollDefinition $poll, ?string $key): void
    {
        $db = $this->database->connection();
        $db->table('feed.feed_polls')->insert([
            'post_id' => $postId, 'poll_id' => $poll->id, 'company_id' => $companyId, 'question' => $poll->question,
            'is_anonymous' => $poll->anonymous, 'allow_multiple' => $poll->multiple, 'allow_vote_change' => $poll->changeable,
            'k_anonymity_min' => $poll->minimum, 'closes_at' => $poll->closesAt->format('Y-m-d H:i:s.uP'),
        ]);
        $options = [];
        foreach ($poll->options as $index => $label) {
            $options[] = ['poll_id' => $poll->id, 'company_id' => $companyId, 'position' => $index + 1, 'label' => $label];
        }
        $db->table('feed.feed_poll_options')->insert($options);
        if ($key !== null) {
            $db->insert("INSERT INTO feed.feed_poll_ephemeral_keys (poll_id, company_id, ciphertext)
                VALUES (?, ?, decode(?, 'hex'))", [$poll->id, $companyId, bin2hex($key)]);
        }
    }

    public function find(string $pollId, bool $forVote): array
    {
        $locking = $forVote ? 'FOR UPDATE OF p' : 'FOR SHARE OF p';
        $row = $this->database->connection()->selectOne("SELECT p.post_id, m.author_id, p.is_anonymous, p.allow_multiple, p.allow_vote_change,
            p.closed_at IS NULL AND p.closes_at > clock_timestamp() AS open, p.closed_at, p.total_voters, p.k_anonymity_min, p.company_id
            FROM feed.feed_polls p
            JOIN feed.feed_post_meta m ON m.post_id = p.post_id
            WHERE p.poll_id = ? {$locking}", [$pollId], false);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.poll_not_found', 'Poll not found.');
        }

        return [
            'post_id' => (string) $row->post_id,
            'author_id' => (string) $row->author_id,
            'anonymous' => $row->is_anonymous === true,
            'multiple' => $row->allow_multiple === true,
            'changeable' => $row->allow_vote_change === true,
            'open' => $row->open === true,
            'closed_at' => $row->closed_at !== null ? (string) $row->closed_at : null,
            'total' => (int) $row->total_voters,
            'minimum' => (int) $row->k_anonymity_min,
            'company_id' => $row->company_id,
        ];
    }

    public function matchesCloseReceipt(string $pollId, string $digest): bool
    {
        return $this->database->connection()->scalar(
            "SELECT EXISTS (SELECT 1 FROM feed.polls
             WHERE poll_id = ? AND close_request_sha256 = decode(?, 'hex')
               AND closed_at > statement_timestamp() - interval '24 hours')",
            [$pollId, $digest],
            false,
        ) === true;
    }

    public function close(string $pollId, ?string $digest = null): array
    {
        $db = $this->database->connection();
        $row = $db->selectOne('SELECT closed_at FROM feed.feed_polls WHERE poll_id = ? FOR UPDATE', [$pollId], false);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.poll_not_found', 'Poll not found.');
        }
        if ($row->closed_at !== null) {
            return ['closed_at' => (string) $row->closed_at, 'transitioned' => false];
        }

        $db->table('feed.feed_poll_ephemeral_keys')->where('poll_id', $pollId)->whereNull('destroyed_at')
            ->update(['ciphertext' => null, 'destroyed_at' => $db->raw('statement_timestamp()')]);
        $db->table('feed.feed_poll_ballots')->where('poll_id', $pollId)->whereNotNull('ballot_token_hash')
            ->update(['ballot_token_hash' => null]);
        $updated = $db->selectOne(
            "UPDATE feed.polls SET closed_at = statement_timestamp(), close_request_sha256 = decode(?, 'hex')
              WHERE poll_id = ? AND closed_at IS NULL RETURNING closed_at",
            [$digest, $pollId],
            false,
        );
        if ($updated === null) {
            $current = $db->selectOne('SELECT closed_at FROM feed.feed_polls WHERE poll_id = ?', [$pollId], false);

            return ['closed_at' => (string) ($current?->closed_at ?? ''), 'transitioned' => false];
        }

        return ['closed_at' => (string) $updated->closed_at, 'transitioned' => true];
    }

    public function requireOptions(string $pollId, array $options): void
    {
        if ($this->database->connection()->table('feed.feed_poll_options')
            ->where('poll_id', $pollId)->whereIn('option_id', $options)->count() !== count($options)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_option', 'Invalid poll option.');
        }
    }

    public function participate(string $pollId, string $actorId, ?string $companyId): bool
    {
        $db = $this->database->connection();
        $row = $db->selectOne('INSERT INTO feed.feed_poll_participation (poll_id, user_id, company_id)
            VALUES (?, ?, ?) ON CONFLICT (poll_id, user_id) DO NOTHING RETURNING true AS inserted',
            [$pollId, $actorId, $companyId], false);
        if ($row === null) {
            return false;
        }
        $db->table('feed.feed_polls')->where('poll_id', $pollId)->increment('total_voters');

        return true;
    }

    public function key(string $pollId): string
    {
        $key = $this->database->connection()->scalar("SELECT encode(ciphertext, 'hex')
            FROM feed.feed_poll_ephemeral_keys WHERE poll_id = ? AND destroyed_at IS NULL", [$pollId], false);
        if (!is_string($key) || ($decoded = hex2bin($key)) === false) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.poll_key_unavailable', 'Poll ephemeral key is unavailable.');
        }

        return $decoded;
    }

    public function replaceBallot(string $pollId, ?string $companyId, array $options, ?string $token): void
    {
        $db = $this->database->connection();
        if ($token !== null) {
            $db->delete("DELETE FROM feed.feed_poll_ballots WHERE poll_id = ? AND ballot_token_hash = decode(?, 'hex')", [$pollId, $token]);
        }
        foreach ($options as $option) {
            $db->insert("INSERT INTO feed.feed_poll_ballots (poll_id, company_id, option_id, ballot_token_hash)
                VALUES (?, ?, ?, decode(?, 'hex'))", [$pollId, $companyId, $option, $token]);
        }
    }

    public function replacePublicVote(string $pollId, ?string $companyId, array $options, string $actorId): void
    {
        $db = $this->database->connection();
        $db->table('feed.feed_poll_public_votes')->where('poll_id', $pollId)->where('user_id', $actorId)->delete();
        $db->table('feed.feed_poll_public_votes')->insert(array_map(static fn (string $option): array => [
            'poll_id' => $pollId, 'company_id' => $companyId, 'option_id' => $option, 'user_id' => $actorId,
        ], $options));
    }

    public function tally(string $pollId, bool $anonymous): array
    {
        $table = $anonymous ? 'feed_poll_ballots' : 'feed_poll_public_votes';
        $rows = $this->database->connection()->select("SELECT o.option_id, o.label, count(v.option_id) AS votes
            FROM feed.feed_poll_options o LEFT JOIN feed.{$table} v ON v.poll_id = o.poll_id AND v.option_id = o.option_id
            WHERE o.poll_id = ? GROUP BY o.option_id, o.label, o.position ORDER BY o.position", [$pollId], false);

        return array_map(static fn (object $row): array => [
            'option_id' => $row->option_id, 'label' => $row->label, 'votes' => (int) $row->votes,
        ], $rows);
    }

    public function closeDue(int $limit): int
    {
        $db = $this->database->connection();
        $rows = $db->select('SELECT poll_id FROM feed.feed_polls WHERE closed_at IS NULL AND closes_at <= clock_timestamp()
            ORDER BY closes_at, poll_id LIMIT ? FOR UPDATE SKIP LOCKED', [$limit], false);
        foreach ($rows as $row) {
            $db->table('feed.feed_poll_ephemeral_keys')->where('poll_id', $row->poll_id)->whereNull('destroyed_at')
                ->update(['ciphertext' => null, 'destroyed_at' => $db->raw('statement_timestamp()')]);
            $db->table('feed.feed_poll_ballots')->where('poll_id', $row->poll_id)->whereNotNull('ballot_token_hash')
                ->update(['ballot_token_hash' => null]);
            $db->table('feed.feed_polls')->where('poll_id', $row->poll_id)->update(['closed_at' => $db->raw('statement_timestamp()')]);
        }

        return count($rows);
    }
}
