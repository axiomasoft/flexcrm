<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;

final class PollSchema
{
    public function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE social.feed_polls (
                poll_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                post_id uuid NOT NULL UNIQUE REFERENCES social.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                question text NOT NULL,
                is_anonymous boolean NOT NULL,
                allow_multiple boolean NOT NULL DEFAULT false,
                allow_vote_change boolean NOT NULL DEFAULT false,
                k_anonymity_min smallint NOT NULL DEFAULT 5 CHECK (k_anonymity_min >= 5),
                closes_at timestamptz(6) NOT NULL,
                closed_at timestamptz(6),
                total_voters integer NOT NULL DEFAULT 0 CHECK (total_voters >= 0),
                UNIQUE NULLS NOT DISTINCT (poll_id, company_id)
            );
            CREATE INDEX feed_polls_close ON social.feed_polls (closes_at, poll_id) WHERE closed_at IS NULL;
            CREATE INDEX feed_polls_company ON social.feed_polls (company_id, poll_id);
            CREATE TABLE social.feed_poll_options (
                option_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                poll_id uuid NOT NULL REFERENCES social.feed_polls ON DELETE CASCADE,
                company_id uuid,
                position smallint NOT NULL CHECK (position BETWEEN 1 AND 50),
                label text NOT NULL,
                UNIQUE (poll_id, position),
                UNIQUE (poll_id, option_id)
            );
            CREATE INDEX feed_poll_options_company ON social.feed_poll_options (company_id, poll_id, position);
            CREATE TABLE social.feed_poll_participation (
                poll_id uuid REFERENCES social.feed_polls ON DELETE CASCADE,
                company_id uuid,
                user_id uuid,
                voted_bucket_at timestamptz(6) NOT NULL DEFAULT date_trunc('hour', clock_timestamp(), 'UTC'),
                PRIMARY KEY (poll_id, user_id),
                CHECK (voted_bucket_at = date_trunc('hour', voted_bucket_at, 'UTC'))
            );
            CREATE INDEX feed_poll_participation_company ON social.feed_poll_participation (company_id, poll_id);
            CREATE TABLE social.feed_poll_ballots (
                ballot_id uuid PRIMARY KEY DEFAULT pg_catalog.gen_random_uuid() CHECK (pg_catalog.uuid_extract_version(ballot_id) IS NOT DISTINCT FROM 4),
                poll_id uuid NOT NULL,
                company_id uuid,
                option_id uuid NOT NULL,
                ballot_token_hash bytea CHECK (octet_length(ballot_token_hash) = 32),
                cast_bucket_at timestamptz(6) NOT NULL DEFAULT date_trunc('hour', clock_timestamp(), 'UTC'),
                FOREIGN KEY (poll_id, option_id) REFERENCES social.feed_poll_options (poll_id, option_id) ON DELETE CASCADE,
                CHECK (cast_bucket_at = date_trunc('hour', cast_bucket_at, 'UTC'))
            );
            CREATE UNIQUE INDEX feed_ballots_change_key ON social.feed_poll_ballots (poll_id, ballot_token_hash, option_id)
                WHERE ballot_token_hash IS NOT NULL;
            CREATE INDEX feed_ballots_tally ON social.feed_poll_ballots (poll_id, option_id);
            CREATE INDEX feed_poll_ballots_company ON social.feed_poll_ballots (company_id, poll_id);
            CREATE TABLE social.feed_poll_ephemeral_keys (
                poll_id uuid PRIMARY KEY REFERENCES social.feed_polls ON DELETE CASCADE,
                company_id uuid,
                ciphertext bytea,
                destroyed_at timestamptz(6),
                CHECK ((ciphertext IS NULL) = (destroyed_at IS NOT NULL))
            );
            CREATE INDEX feed_poll_ephemeral_keys_company ON social.feed_poll_ephemeral_keys (company_id, poll_id);
            CREATE TABLE social.feed_poll_public_votes (
                poll_id uuid,
                company_id uuid,
                option_id uuid,
                user_id uuid,
                PRIMARY KEY (poll_id, option_id, user_id),
                FOREIGN KEY (poll_id, option_id) REFERENCES social.feed_poll_options (poll_id, option_id) ON DELETE CASCADE
            );
            CREATE INDEX feed_poll_public_votes_company ON social.feed_poll_public_votes (company_id, poll_id);
            CREATE FUNCTION social.forbid_public_vote_on_anonymous_poll()
                RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, social, pg_temp AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM social.feed_polls p WHERE p.poll_id = NEW.poll_id
                    AND p.company_id IS NOT DISTINCT FROM NEW.company_id AND NOT p.is_anonymous) THEN
                    RAISE EXCEPTION 'Identified votes require a public poll' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION social.forbid_public_vote_on_anonymous_poll() FROM PUBLIC;
            CREATE TRIGGER feed_public_vote_guard BEFORE INSERT OR UPDATE ON social.feed_poll_public_votes
                FOR EACH ROW EXECUTE FUNCTION social.forbid_public_vote_on_anonymous_poll();
            CREATE FUNCTION social.keep_poll_identity_v1()
                RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, social, pg_temp AS $$
            BEGIN
                IF NEW.is_anonymous <> OLD.is_anonymous OR NEW.k_anonymity_min < OLD.k_anonymity_min
                   OR NEW.company_id IS DISTINCT FROM OLD.company_id OR NEW.post_id <> OLD.post_id THEN
                    RAISE EXCEPTION 'Poll identity and anonymity are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION social.keep_poll_identity_v1() FROM PUBLIC;
            CREATE TRIGGER feed_poll_identity_guard BEFORE UPDATE ON social.feed_polls
                FOR EACH ROW EXECUTE FUNCTION social.keep_poll_identity_v1();
            SQL);
    }
}
