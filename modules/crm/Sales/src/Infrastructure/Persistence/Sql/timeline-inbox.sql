CREATE TABLE crm.crm_timeline (
    id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    occurred_at timestamptz NOT NULL,
    entry_type varchar(64) NOT NULL,
    visibility_scope varchar(24) NOT NULL CHECK (visibility_scope IN ('public_to_record','internal_team','finance_restricted','private_author')),
    author_id uuid,
    source_module varchar(32) NOT NULL,
    source_event_id uuid,
    source_ref_type varchar(64),
    source_ref_id uuid,
    title varchar(255),
    body text,
    payload jsonb NOT NULL DEFAULT '{}',
    is_editable boolean NOT NULL DEFAULT false,
    edited_at timestamptz,
    hidden_at timestamptz,
    hidden_by uuid,
    hide_reason text,
    PRIMARY KEY (id, occurred_at),
    CHECK (is_editable = (entry_type = 'note')),
    CHECK (visibility_scope <> 'private_author' OR author_id IS NOT NULL)
) PARTITION BY RANGE (occurred_at);

CREATE UNIQUE INDEX crm_timeline_source_event_uq ON crm.crm_timeline (company_id, source_event_id, occurred_at)
    WHERE source_event_id IS NOT NULL;

CREATE TABLE crm.crm_timeline_targets (
    company_id uuid NOT NULL,
    entity_type varchar(32) COLLATE "C" NOT NULL,
    entity_id uuid NOT NULL,
    occurred_at timestamptz NOT NULL,
    timeline_id uuid NOT NULL,
    visibility_scope varchar(24) NOT NULL CHECK (visibility_scope IN ('public_to_record','internal_team','finance_restricted','private_author')),
    author_id uuid,
    is_hidden boolean NOT NULL DEFAULT false,
    is_primary_target boolean NOT NULL DEFAULT false,
    PRIMARY KEY (company_id, entity_type, entity_id, occurred_at, timeline_id)
) PARTITION BY RANGE (occurred_at);

-- TimelineWriter keeps the pair atomic. Retention can detach both parents without an FK lock.
CREATE INDEX crm_timeline_targets_visible_idx ON crm.crm_timeline_targets
    (company_id, entity_type, entity_id, occurred_at DESC, timeline_id DESC)
    INCLUDE (visibility_scope, author_id) WHERE is_hidden = false;

CREATE TABLE crm.crm_activities (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    activity_type varchar(16) NOT NULL CHECK (activity_type IN ('call','email','meeting')),
    status varchar(16) NOT NULL CHECK (status IN ('planned','done','canceled','missed')),
    direction varchar(3) NOT NULL CHECK (direction IN ('in','out')),
    subject varchar(255) NOT NULL,
    description text,
    owner_id uuid NOT NULL,
    owner_department_id uuid,
    scheduled_at timestamptz,
    due_at timestamptz,
    completed_at timestamptz,
    duration_sec int CHECK (duration_sec >= 0),
    is_private boolean NOT NULL DEFAULT false,
    calendar_event_id uuid,
    email_meta jsonb,
    call_meta jsonb,
    archived_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    UNIQUE (company_id, id)
);

CREATE UNIQUE INDEX crm_activities_email_message_uq ON crm.crm_activities (company_id, (email_meta->>'message_id'))
    WHERE activity_type = 'email' AND email_meta->>'message_id' IS NOT NULL AND archived_at IS NULL;
CREATE INDEX crm_activities_calendar_idx ON crm.crm_activities (company_id, calendar_event_id);

CREATE TABLE crm.crm_activity_targets (
    company_id uuid NOT NULL,
    activity_id uuid NOT NULL,
    entity_type varchar(32) COLLATE "C" NOT NULL CHECK (entity_type IN ('company','contact','request','lead','deal')),
    entity_id uuid NOT NULL,
    is_primary boolean NOT NULL DEFAULT false,
    PRIMARY KEY (activity_id, entity_type, entity_id),
    FOREIGN KEY (company_id, activity_id) REFERENCES crm.crm_activities (company_id, id) ON DELETE CASCADE
);

CREATE INDEX crm_activity_targets_entity_idx ON crm.crm_activity_targets (company_id, entity_type, entity_id);

CREATE TABLE crm.crm_conversations (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    parent_conversation_id uuid,
    thread_epoch int NOT NULL DEFAULT 1 CHECK (thread_epoch > 0),
    channel_type varchar(16) NOT NULL CHECK (channel_type IN ('email','chat','messenger','form','call','sms')),
    external_channel_id varchar(255),
    external_thread_key varchar(255) NOT NULL,
    chatom_channel_id uuid,
    status varchar(16) NOT NULL DEFAULT 'unassigned' CHECK (status IN ('unassigned','pending_review','assigned','linked','closed','spam')),
    match_confidence varchar(8) NOT NULL DEFAULT 'none' CHECK (match_confidence IN ('exact','fuzzy','none')),
    match_candidates_jsonb jsonb NOT NULL DEFAULT '[]',
    contact_id uuid,
    crm_company_id uuid,
    assigned_user_id uuid,
    queue_department_id uuid,
    priority_rank smallint NOT NULL DEFAULT 0,
    unread_count int NOT NULL DEFAULT 0 CHECK (unread_count >= 0),
    last_message_preview varchar(200),
    last_message_at timestamptz,
    last_inbound_at timestamptz,
    sla_due_at timestamptz,
    closed_at timestamptz,
    version int NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    UNIQUE (company_id, channel_type, external_thread_key, thread_epoch),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, contact_id) REFERENCES crm.crm_contacts (company_id, id),
    FOREIGN KEY (company_id, crm_company_id) REFERENCES crm.crm_companies (company_id, id),
    FOREIGN KEY (company_id, parent_conversation_id) REFERENCES crm.crm_conversations (company_id, id)
);

CREATE INDEX crm_conversations_queue_idx ON crm.crm_conversations
    (company_id, queue_department_id, priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC, id)
    WHERE status = 'unassigned';

CREATE INDEX crm_conversations_company_queue_idx ON crm.crm_conversations
    (company_id, priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC, id)
    WHERE status = 'unassigned';

CREATE TABLE crm.crm_routing_cursors (
    company_id uuid NOT NULL,
    queue_department_id uuid NOT NULL,
    last_assigned_user_id uuid,
    updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (company_id, queue_department_id)
);

CREATE INDEX crm_timeline_targets_entry_idx ON crm.crm_timeline_targets (company_id, timeline_id, occurred_at);
