-- Idempotent PostgreSQL migration to heal split 1-to-1 webtexting rows into
-- Accelerate Networks' canonical wire format: 1NXXNXXXXXX (11 digits, no '+').
--
-- Verified against live sfo & sfo2 schemas (2026-12-16):
--   * 100% of webtexting_destinations are already 1XXXXXXXXXX
--   * 99.4%+ of webtexting_threads & 99.9%+ of webtexting_messages are already 1XXXXXXXXXX
--   * Preserves 1-6 digit extensions/short codes, 12+ digit numbers, UUIDs, and usernames.
--
-- ALWAYS take a pg_dump backup before running in production.

BEGIN;

CREATE OR REPLACE FUNCTION pg_temp.canonical_wire(raw text) RETURNS text AS $$
DECLARE
    trimmed text;
    digits  text;
BEGIN
    IF raw IS NULL THEN RETURN NULL; END IF;
    trimmed := btrim(replace(replace(raw, chr(160), ' '), '%20', ' '));
    IF trimmed = '' OR trimmed !~ '^[0-9 .\-()+]+$' THEN RETURN raw; END IF;
    IF position('+' in substring(trimmed from 2)) > 0 THEN RETURN raw; END IF;
    digits := regexp_replace(trimmed, '[^0-9]', '', 'g');
    IF length(digits) = 10 AND left(trimmed, 1) <> '+' AND digits ~ '^[2-9][0-9]{2}[2-9][0-9]{6}$' THEN
        RETURN '1' || digits;
    ELSIF length(digits) = 11 AND digits ~ '^1[2-9][0-9]{2}[2-9][0-9]{6}$' THEN
        RETURN digits;
    END IF;
    RETURN raw;
END;
$$ LANGUAGE plpgsql IMMUTABLE;

-- 1. Normalize webtexting_messages (from_number, to_number)
UPDATE webtexting_messages
SET from_number = pg_temp.canonical_wire(from_number)
WHERE from_number IS NOT NULL AND from_number <> pg_temp.canonical_wire(from_number);

UPDATE webtexting_messages
SET to_number = pg_temp.canonical_wire(to_number)
WHERE to_number IS NOT NULL AND to_number <> pg_temp.canonical_wire(to_number);

-- 2. Normalize webtexting_subscriptions (remote_identifier)
UPDATE webtexting_subscriptions
SET remote_identifier = pg_temp.canonical_wire(remote_identifier)
WHERE remote_identifier IS NOT NULL AND remote_identifier <> pg_temp.canonical_wire(remote_identifier);

-- 3. Normalize webtexting_destinations (idempotent safety check)
UPDATE webtexting_destinations
SET phone_number = pg_temp.canonical_wire(phone_number)
WHERE phone_number IS NOT NULL AND phone_number <> pg_temp.canonical_wire(phone_number);

-- 4. Normalize 1-to-1 webtexting_threads
UPDATE webtexting_threads
SET remote_number = pg_temp.canonical_wire(remote_number),
    local_number  = pg_temp.canonical_wire(local_number)
WHERE group_uuid IS NULL
  AND (
    (remote_number IS NOT NULL AND remote_number <> pg_temp.canonical_wire(remote_number)) OR
    (local_number  IS NOT NULL AND local_number  <> pg_temp.canonical_wire(local_number))
  );

-- 5. Deduplicate merged 1-to-1 webtexting_threads and repoint webtexting_threads_last_seen
CREATE TEMP TABLE thread_merge_map AS
WITH ranked AS (
    SELECT
        thread_uuid,
        domain_uuid,
        local_number,
        remote_number,
        MAX(last_message) OVER (PARTITION BY domain_uuid, local_number, remote_number) AS max_last_message,
        FIRST_VALUE(thread_uuid) OVER (
            PARTITION BY domain_uuid, local_number, remote_number
            ORDER BY last_message DESC NULLS LAST, thread_uuid
        ) AS keeper_uuid
    FROM webtexting_threads
    WHERE group_uuid IS NULL AND remote_number IS NOT NULL AND local_number IS NOT NULL
)
SELECT thread_uuid AS dup_uuid, keeper_uuid, max_last_message
FROM ranked
WHERE thread_uuid <> keeper_uuid;

UPDATE webtexting_threads t
SET last_message = m.max_last_message
FROM (SELECT DISTINCT keeper_uuid, max_last_message FROM thread_merge_map) m
WHERE t.thread_uuid = m.keeper_uuid;

UPDATE webtexting_threads_last_seen ls
SET thread_uuid = m.keeper_uuid
FROM thread_merge_map m
WHERE ls.thread_uuid = m.dup_uuid;

DELETE FROM webtexting_threads_last_seen a
USING webtexting_threads_last_seen b
WHERE a.thread_uuid = b.thread_uuid
  AND a.extension_uuid = b.extension_uuid
  AND a.domain_uuid = b.domain_uuid
  AND (a.timestamp < b.timestamp OR (a.timestamp = b.timestamp AND a.last_seen_uuid::text < b.last_seen_uuid::text));

DELETE FROM webtexting_threads t
USING thread_merge_map m
WHERE t.thread_uuid = m.dup_uuid;

COMMIT;
