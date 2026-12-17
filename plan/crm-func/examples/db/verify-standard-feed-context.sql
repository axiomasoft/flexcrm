SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.actor_id='20000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_role_id='30000000-0000-7000-8000-000000000001';
SET LOCAL feed.publication_incarnation='09000000-0000-7000-8000-000000000002';
SET LOCAL feed.publication_recovery_generation='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
\set department_path ''
\set group_id ''
\set kind announcement
\set requires_ack true
\if :department
SET LOCAL flexcrm.company_mode='scoped';
\set surface dept.feed
\set target 62000000-0000-7000-8000-000000000007
\set native_target 62000000-0000-7000-8000-000000000007
\set department_path d_62000000000070008000000000000007
\set owner_kind department
\set package_kind flexcrm.department-feed
\set package_post 62000000-0000-7000-8000-000000000011
\set command_key 62000000-0000-7000-8000-000000000009
\set event_id 62000000-0000-7000-8000-000000000013
\elif :group
SET LOCAL flexcrm.company_mode='scoped';
\set surface group.feed
\set target 62000000-0000-7000-8000-000000000008
\set native_target 10000000-0000-7000-8000-000000000001:62000000-0000-7000-8000-000000000008
\set group_id 62000000-0000-7000-8000-000000000008
\set owner_kind group
\set package_kind flexcrm.group-feed
\set package_post 62000000-0000-7000-8000-000000000012
\set command_key 62000000-0000-7000-8000-000000000010
\set event_id 62000000-0000-7000-8000-000000000014
\elif :holding
SET LOCAL flexcrm.company_mode='holding_all';
\set surface holding.feed
\set target 90000000-0000-7000-8000-000000000001
\set native_target 90000000-0000-7000-8000-000000000001
\set owner_kind holding
\set package_kind flexcrm.holding-feed
\set kind post
\set requires_ack false
\set package_post 62000000-0000-7000-8000-000000000004
\set command_key 62000000-0000-7000-8000-000000000002
\set event_id 62000000-0000-7000-8000-000000000006
\else
SET LOCAL flexcrm.company_mode='scoped';
\set surface company.feed
\set target 10000000-0000-7000-8000-000000000001
\set native_target 10000000-0000-7000-8000-000000000001
\set owner_kind company
\set package_kind flexcrm.announcements
\set package_post 62000000-0000-7000-8000-000000000003
\set command_key 62000000-0000-7000-8000-000000000001
\set event_id 62000000-0000-7000-8000-000000000005
\endif
