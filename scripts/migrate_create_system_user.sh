#!/bin/bash
# migrate_create_system_user.sh — create system user (uid 0) for global plugin storage
# Safe to run multiple times: idempotent, uses ON CONFLICT DO NOTHING

set -euo pipefail

# Requires:
#   - pgcrypto extension (for gen_salt() and crypt())
#   - ttrss database accessible via psql
#   - Database user with write access to ttrss_plugin_storage

DB_HOST="${TTRSS_DB_HOST:-localhost}"
DB_PORT="${TTRSS_DB_PORT:-5432}"
DB_NAME="${TTRSS_DB_NAME:-ttrss}"
DB_USER="${TTRSS_DB_USER:-ttrss}"
DB_PASS="${TTRSS_DB_PASS:-}"

if [ -n "$DB_PASS" ]; then
  export PGPASSWORD="$DB_PASS"
fi

psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" << 'SQL'
-- 1. Enable pgcrypto for bcrypt password hashing
CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- 2. Insert system user (uid 0) with a random, unguessable password that's never used
-- ON CONFLICT avoids error if user already exists
INSERT INTO ttrss_users (id, login, pwd_hash, email, full_name, access_level, email_digest)
VALUES (0, '__system', crypt('$(openssl rand -base64 32)', gen_salt('bf')), '', '', 0, false)
ON CONFLICT (id) DO NOTHING;

-- 3. Ensure unique constraint on plugin_storage to prevent duplicate rows per plugin
-- (owner_uid=0 would accumulate duplicates otherwise)
CREATE UNIQUE INDEX IF NOT EXISTS ttrss_plugin_storage_owner_uid_name_idx
  ON ttrss_plugin_storage (owner_uid, name);

-- 4. Clean up any existing duplicates (keep first by id)
DELETE FROM ttrss_plugin_storage
WHERE id NOT IN (
  SELECT MIN(id) FROM ttrss_plugin_storage
  GROUP BY owner_uid, name
);

-- 5. Reset sequence so future user ids don't collide with 0
SELECT setval('ttrss_users_id_seq', (SELECT COALESCE(MAX(id),0) FROM ttrss_users));
SQL

echo "System user (uid 0) and unique index created/verified."
