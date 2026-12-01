ALTER TABLE office_ops.cal_calendars
    ADD kind text NOT NULL CHECK (kind IN ('personal','group','company','resource')),
    ADD name text NOT NULL,
    ADD owner_user_id uuid,
    ADD group_id uuid,
    ADD is_default boolean NOT NULL DEFAULT false,
    ADD caldav_uri text NOT NULL CHECK (caldav_uri ~ '^[A-Za-z0-9_-]{1,128}$'),
    ADD sync_token_seq bigint NOT NULL DEFAULT 1 CHECK (sync_token_seq >= 1),
    ADD ctag bigint NOT NULL DEFAULT 1,
    ADD caldav_active_role_id uuid,
    ADD caldav_password_hash text CHECK (caldav_password_hash LIKE '$argon2id$%'),
    ADD CHECK ((caldav_active_role_id IS NULL) = (caldav_password_hash IS NULL)),
    ADD company_default_acl text NOT NULL DEFAULT 'none' CHECK (company_default_acl IN ('none','view_busy','view','edit')),
    ADD UNIQUE (company_id, caldav_uri),
    ADD CHECK (kind <> 'personal' OR owner_user_id IS NOT NULL),
    ADD CHECK (kind <> 'group' OR group_id IS NOT NULL);
CREATE UNIQUE INDEX cal_default_personal_uq ON office_ops.cal_calendars (company_id, owner_user_id)
    WHERE kind = 'personal' AND is_default;

ALTER TABLE office_ops.cal_calendar_shares
    ADD calendar_id uuid NOT NULL,
    ADD grantee_type text NOT NULL CHECK (grantee_type IN ('user','department','group')),
    ADD grantee_id uuid NOT NULL,
    ADD access_level text NOT NULL CHECK (access_level IN ('view_busy','view','edit')),
    ADD access_rank smallint GENERATED ALWAYS AS
        ((CASE access_level WHEN 'view_busy' THEN 10 WHEN 'view' THEN 20 WHEN 'edit' THEN 30 END)::smallint) STORED,
    ADD UNIQUE (calendar_id, grantee_type, grantee_id),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id) ON DELETE CASCADE;

ALTER TABLE office_ops.cal_booking_types
    ADD slug text NOT NULL,
    ADD public_token text NOT NULL UNIQUE CHECK (public_token ~ '^[0-9a-f]{64}$'),
    ADD is_public boolean NOT NULL DEFAULT false,
    ADD assignment_mode text NOT NULL CHECK (assignment_mode IN ('single','collective','round_robin')),
    ADD fixed_host_user_ids uuid[] NOT NULL DEFAULT '{}',
    ADD rr_hosts_jsonb jsonb NOT NULL DEFAULT '{}'
        CHECK (jsonb_typeof(rr_hosts_jsonb) = 'object'),
    ADD hold_ttl_seconds integer NOT NULL DEFAULT 600 CHECK (hold_ttl_seconds BETWEEN 120 AND 1800),
    ADD duration_minutes integer NOT NULL DEFAULT 30 CHECK (duration_minutes BETWEEN 5 AND 480),
    ADD pdn_consent_version text NOT NULL,
    ADD pdn_consent_text_sha256 text NOT NULL CHECK (pdn_consent_text_sha256 ~ '^[0-9a-f]{64}$'),
    ADD UNIQUE (company_id, slug);
GRANT SELECT (id, company_id, public_token, is_public) ON office_ops.cal_booking_types TO org_tree_reader;
CREATE POLICY p_cal_booking_types_token_resolver ON office_ops.cal_booking_types FOR SELECT TO org_tree_reader USING (is_public);

ALTER TABLE office_ops.cal_events
    ADD calendar_id uuid NOT NULL,
    ADD ical_uid text NOT NULL,
    ADD title text NOT NULL DEFAULT '',
    ADD description text,
    ADD series_root_id uuid,
    ADD split_from_event_id uuid,
    ADD status text NOT NULL DEFAULT 'confirmed' CHECK (status IN ('tentative','confirmed','cancelled')),
    ADD visibility text NOT NULL DEFAULT 'default' CHECK (visibility IN ('default','public','private','confidential')),
    ADD transparency text NOT NULL DEFAULT 'opaque' CHECK (transparency IN ('opaque','transparent')),
    ADD timezone text NOT NULL,
    ADD dtstart_local timestamp NOT NULL,
    ADD dtstart_utc timestamptz NOT NULL,
    ADD duration_seconds integer NOT NULL CHECK (duration_seconds BETWEEN 1 AND 31622400),
    ADD rrule text,
    ADD dst_gap_policy text NOT NULL DEFAULT 'rfc5545_omit' CHECK (dst_gap_policy = 'rfc5545_omit'),
    ADD dst_adjusted boolean NOT NULL DEFAULT false,
    ADD tzdata_version text NOT NULL,
    ADD materialized_until timestamptz,
    ADD paired_crm_activity_id uuid,
    ADD buffer_before_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_before_minutes BETWEEN 0 AND 120),
    ADD buffer_after_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_after_minutes BETWEEN 0 AND 120),
    ADD booking_type_id uuid,
    ADD ical_object_uri text,
    ADD ical_data text,
    ADD updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    ADD UNIQUE (calendar_id, ical_uid),
    ADD UNIQUE (calendar_id, ical_object_uri),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id),
    ADD FOREIGN KEY (company_id, series_root_id) REFERENCES office_ops.cal_events (company_id, id),
    ADD FOREIGN KEY (company_id, split_from_event_id) REFERENCES office_ops.cal_events (company_id, id),
    ADD FOREIGN KEY (company_id, booking_type_id) REFERENCES office_ops.cal_booking_types (company_id, id);
CREATE UNIQUE INDEX cal_event_paired_activity_uq ON office_ops.cal_events (paired_crm_activity_id)
    WHERE paired_crm_activity_id IS NOT NULL;

ALTER TABLE office_ops.cal_event_overrides
    ADD event_id uuid NOT NULL,
    ADD recurrence_id_utc timestamptz NOT NULL,
    ADD recurrence_id_local timestamp NOT NULL,
    ADD override_kind text NOT NULL CHECK (override_kind IN ('modified','cancelled')),
    ADD overridden_fields text[] NOT NULL DEFAULT '{}',
    ADD changes jsonb NOT NULL DEFAULT '{}',
    ADD UNIQUE (event_id, recurrence_id_utc),
    ADD FOREIGN KEY (company_id, event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE CASCADE;

ALTER TABLE office_ops.cal_event_instances
    ADD calendar_id uuid NOT NULL,
    ADD event_id uuid NOT NULL,
    ADD override_id uuid,
    ADD recurrence_id_utc timestamptz NOT NULL,
    ADD starts_at timestamptz NOT NULL,
    ADD ends_at timestamptz NOT NULL,
    ADD slot tstzrange GENERATED ALWAYS AS (pg_catalog.tstzrange(starts_at, ends_at, '[)')) STORED,
    ADD buffered_slot tstzrange NOT NULL,
    ADD status text NOT NULL CHECK (status IN ('tentative','confirmed','cancelled')),
    ADD transparency text NOT NULL CHECK (transparency IN ('opaque','transparent')),
    ADD CHECK (starts_at < ends_at AND isfinite(starts_at) AND isfinite(ends_at)),
    ADD CHECK (NOT isempty(buffered_slot) AND isfinite(lower(buffered_slot)) IS TRUE
        AND isfinite(upper(buffered_slot)) IS TRUE AND lower_inc(buffered_slot) AND NOT upper_inc(buffered_slot)
        AND buffered_slot @> slot),
    ADD UNIQUE (event_id, recurrence_id_utc),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id),
    ADD FOREIGN KEY (company_id, event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE CASCADE,
    ADD FOREIGN KEY (company_id, override_id) REFERENCES office_ops.cal_event_overrides (company_id, id) ON DELETE SET NULL (override_id);
CREATE INDEX cal_instances_busy_gist ON office_ops.cal_event_instances USING gist
    (company_id ext.gist_uuid_ops, calendar_id ext.gist_uuid_ops, buffered_slot)
    WHERE status <> 'cancelled' AND transparency = 'opaque';

ALTER TABLE office_ops.cal_attendees
    ADD event_id uuid NOT NULL,
    ADD override_id uuid,
    ADD attendee_type text NOT NULL CHECK (attendee_type IN ('user','contact','external','resource')),
    ADD user_id uuid,
    ADD crm_contact_id uuid,
    ADD email text,
    ADD email_normalized text GENERATED ALWAYS AS (pg_catalog.lower(pg_catalog.btrim(email))) STORED,
    ADD role text NOT NULL DEFAULT 'required',
    ADD partstat text NOT NULL DEFAULT 'needs_action' CHECK (partstat IN ('needs_action','accepted','declined','tentative')),
    ADD FOREIGN KEY (company_id, event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE CASCADE,
    ADD FOREIGN KEY (company_id, override_id) REFERENCES office_ops.cal_event_overrides (company_id, id) ON DELETE CASCADE;
CREATE INDEX cal_attendee_email_idx ON office_ops.cal_attendees (company_id, email_normalized);

ALTER TABLE office_ops.cal_reminders
    ADD event_id uuid NOT NULL,
    ADD user_id uuid NOT NULL,
    ADD trigger_kind text NOT NULL,
    ADD offset_minutes integer NOT NULL CHECK (offset_minutes BETWEEN 0 AND 43200),
    ADD next_fire_at timestamptz,
    ADD fired_at timestamptz,
    ADD wakeup_id uuid,
    ADD FOREIGN KEY (company_id, event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE CASCADE;

ALTER TABLE office_ops.cal_resources
    ADD calendar_id uuid NOT NULL UNIQUE,
    ADD kind text NOT NULL CHECK (kind IN ('meeting_room','equipment','vehicle')),
    ADD code text NOT NULL,
    ADD capacity integer NOT NULL CHECK (capacity > 0),
    ADD booking_window_days integer NOT NULL DEFAULT 180 CHECK (booking_window_days BETWEEN 1 AND 365),
    ADD UNIQUE (company_id, code),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id) ON DELETE RESTRICT;

ALTER TABLE office_ops.cal_resource_bookings
    ADD resource_id uuid NOT NULL,
    ADD event_id uuid,
    ADD event_instance_id uuid,
    ADD booking_group_id uuid,
    ADD booked_by uuid NOT NULL,
    ADD slot tstzrange NOT NULL,
    ADD status text NOT NULL CHECK (status IN ('held','confirmed','cancelled','expired','released')),
    ADD held_until timestamptz,
    ADD idempotency_key text NOT NULL,
    ADD UNIQUE (company_id, booked_by, idempotency_key),
    ADD CHECK (status <> 'held' OR held_until IS NOT NULL),
    ADD CHECK (NOT isempty(slot) AND isfinite(lower(slot)) IS TRUE AND isfinite(upper(slot)) IS TRUE
        AND lower_inc(slot) AND NOT upper_inc(slot)),
    ADD FOREIGN KEY (company_id, resource_id) REFERENCES office_ops.cal_resources (company_id, id) ON DELETE RESTRICT,
    ADD FOREIGN KEY (company_id, event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE SET NULL (event_id),
    ADD FOREIGN KEY (company_id, event_instance_id) REFERENCES office_ops.cal_event_instances (company_id, id) ON DELETE SET NULL (event_instance_id),
    ADD CONSTRAINT excl_cal_resource_bookings_no_overlap
        EXCLUDE USING gist (resource_id ext.gist_uuid_ops WITH =, slot WITH &&) WHERE (status IN ('held','confirmed'));

ALTER TABLE office_ops.cal_sync_connections
    ADD calendar_id uuid NOT NULL,
    ADD provider text NOT NULL CHECK (provider IN ('caldav','google','msgraph')),
    ADD endpoint text NOT NULL,
    ADD secret_key_version integer NOT NULL CHECK (secret_key_version > 0),
    ADD secret_nonce bytea NOT NULL CHECK (octet_length(secret_nonce) = 24),
    ADD secret_ciphertext bytea NOT NULL CHECK (octet_length(secret_ciphertext) >= 16),
    ADD secret_rotated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    ADD rotation_status text NOT NULL DEFAULT 'ok' CHECK (rotation_status IN ('ok','soft_due','overdue_alert')),
    ADD sync_cursor text,
    ADD sync_revision bigint NOT NULL DEFAULT 0,
    ADD conflict_policy text NOT NULL DEFAULT 'remote_wins_with_audit' CHECK (conflict_policy = 'remote_wins_with_audit'),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id) ON DELETE CASCADE;

ALTER TABLE office_ops.cal_sync_event_map
    ADD connection_id uuid NOT NULL,
    ADD cal_event_id uuid,
    ADD external_uid text NOT NULL,
    ADD external_href text,
    ADD external_etag text,
    ADD last_pushed_etag text,
    ADD last_synced_hash varchar(96) CHECK (last_synced_hash ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    ADD raw_ical text,
    ADD last_conflict_fields jsonb NOT NULL DEFAULT '[]',
    ADD UNIQUE (connection_id, external_uid),
    ADD FOREIGN KEY (company_id, connection_id) REFERENCES office_ops.cal_sync_connections (company_id, id) ON DELETE CASCADE,
    ADD FOREIGN KEY (company_id, cal_event_id) REFERENCES office_ops.cal_events (company_id, id) ON DELETE SET NULL (cal_event_id);

ALTER TABLE office_ops.cal_calendar_changes
    ADD calendar_id uuid NOT NULL,
    ADD sync_token_seq bigint NOT NULL,
    ADD object_uri text NOT NULL,
    ADD change_kind text NOT NULL CHECK (change_kind IN ('added','modified','deleted')),
    ADD UNIQUE (calendar_id, sync_token_seq),
    ADD FOREIGN KEY (company_id, calendar_id) REFERENCES office_ops.cal_calendars (company_id, id) ON DELETE CASCADE;

ALTER TABLE office_ops.cal_sync_outbound_intents
    ADD connection_id uuid NOT NULL,
    ADD cal_event_id uuid NOT NULL,
    ADD status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','in_flight','pushed','superseded','reconcile','rebase')),
    ADD operation_id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
    ADD claimed_at timestamptz,
    ADD revision bigint NOT NULL DEFAULT 1,
    ADD sent_revision bigint,
    ADD sent_ical text,
    ADD ical_data text NOT NULL,
    ADD UNIQUE (connection_id, cal_event_id),
    ADD UNIQUE (operation_id),
    ADD FOREIGN KEY (company_id, connection_id) REFERENCES office_ops.cal_sync_connections (company_id, id) ON DELETE CASCADE,
    ADD FOREIGN KEY (company_id, cal_event_id) REFERENCES office_ops.cal_events (company_id, id);

ALTER TABLE office_ops.cal_booking_consents
    ADD booking_type_id uuid NOT NULL,
    ADD hold_id uuid NOT NULL,
    ADD pdn_consent_version text NOT NULL,
    ADD pdn_consent_text_sha256 text NOT NULL CHECK (pdn_consent_text_sha256 ~ '^[0-9a-f]{64}$'),
    ADD guest_ip_masked inet NOT NULL CHECK (masklen(guest_ip_masked) IN (24, 48)),
    ADD retain_until timestamptz NOT NULL DEFAULT (pg_catalog.now() + interval '3 years'),
    ADD UNIQUE (company_id, booking_type_id, hold_id, id),
    ADD UNIQUE (hold_id),
    ADD FOREIGN KEY (company_id, booking_type_id) REFERENCES office_ops.cal_booking_types (company_id, id) ON DELETE RESTRICT;
REVOKE UPDATE, DELETE ON office_ops.cal_booking_consents FROM crm_core_runtime, crm_core_worker;
ALTER POLICY p_cal_booking_consents_system ON office_ops.cal_booking_consents
    USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system' AND retain_until <= pg_catalog.now());

ALTER TABLE office_ops.cal_booking_holds
    ADD booking_group_id uuid NOT NULL,
    ADD booking_type_id uuid NOT NULL,
    ADD assigned_host_user_id uuid NOT NULL,
    ADD slot tstzrange NOT NULL,
    ADD status text NOT NULL DEFAULT 'held' CHECK (status IN ('held','confirmed','expired','cancelled')),
    ADD held_until timestamptz NOT NULL,
    ADD is_external_guest boolean NOT NULL DEFAULT true,
    ADD guest_capability_hash text NOT NULL CHECK (guest_capability_hash ~ '^[0-9a-f]{64}$'),
    ADD consent_id uuid,
    ADD CHECK (NOT (status = 'confirmed' AND is_external_guest) OR consent_id IS NOT NULL),
    ADD CHECK (NOT isempty(slot) AND isfinite(lower(slot)) IS TRUE AND isfinite(upper(slot)) IS TRUE
        AND lower_inc(slot) AND NOT upper_inc(slot)),
    ADD FOREIGN KEY (company_id, booking_type_id) REFERENCES office_ops.cal_booking_types (company_id, id) ON DELETE RESTRICT,
    ADD FOREIGN KEY (company_id, booking_type_id, id, consent_id)
        REFERENCES office_ops.cal_booking_consents (company_id, booking_type_id, hold_id, id) ON DELETE RESTRICT,
    ADD CONSTRAINT excl_cal_booking_holds_no_overlap
        EXCLUDE USING gist (assigned_host_user_id ext.gist_uuid_ops WITH =, slot WITH &&) WHERE (status = 'held');
CREATE INDEX cal_booking_hold_type_idx ON office_ops.cal_booking_holds (company_id, booking_type_id, status, held_until);
CREATE INDEX cal_booking_confirmed_gist ON office_ops.cal_booking_holds USING gist
    (company_id ext.gist_uuid_ops, assigned_host_user_id ext.gist_uuid_ops, slot) WHERE status = 'confirmed';
