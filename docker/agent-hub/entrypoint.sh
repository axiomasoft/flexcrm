#!/bin/sh
set -eu

IFS= read -r key </run/secrets/ai/agenthub_api_key || [ -n "$key" ]
case "$key" in
    sk-agenthub-flexcrm.*) AGENTHUB_CLIENT_SECRET=${key#sk-agenthub-flexcrm.} ;;
    *) exit 1 ;;
esac
IFS= read -r password </run/secrets/agent-hub/database_password || [ -n "$password" ]
case "$password" in
    ''|*[!a-zA-Z0-9_-]*) exit 1 ;;
esac
case "$AGENTHUB_CLIENT_SECRET" in
    ''|*[!a-zA-Z0-9_-]*) exit 1 ;;
esac
export AGENTHUB_CLIENT_SECRET
export DATABASE_URL="postgresql://agenthub_runtime:${password}@agenthub-db:5432/agenthub"
exec /usr/local/bin/agenthub-server "$@"
