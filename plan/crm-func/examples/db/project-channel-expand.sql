-- F2.2 · 2026_12_18_001022_bind_project_channel.php, роль в транзакции messenger_migrator.
SET LOCAL ROLE messenger_owner;
ALTER TABLE messenger.channel_scopes
    ADD COLUMN project_id uuid,
    ADD CONSTRAINT channel_scopes_project_private CHECK (
        project_id IS NULL OR (company_id IS NOT NULL AND visibility_scope = 'company_private' AND channel_kind = 'team_private')
    ) NOT VALID;
RESET ROLE;
