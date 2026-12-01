#!/bin/sh
set -eu

password=$(cat /run/secrets/agent-hub/database_password)
case "$password" in
    ''|*[!a-zA-Z0-9_-]*) exit 1 ;;
esac
AGENTHUB_DB_INIT_PASSWORD="$password" PGPASSWORD="$POSTGRES_PASSWORD" \
    psql --username "$POSTGRES_USER" --dbname agenthub --set ON_ERROR_STOP=1 <<'SQL'
\getenv runtime_password AGENTHUB_DB_INIT_PASSWORD
CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA public;
CREATE ROLE agenthub_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'runtime_password';
REVOKE CONNECT ON DATABASE agenthub, postgres, template1 FROM PUBLIC;
GRANT CONNECT ON DATABASE agenthub TO agenthub_runtime;
GRANT USAGE, CREATE ON SCHEMA public TO agenthub_runtime;
SQL
