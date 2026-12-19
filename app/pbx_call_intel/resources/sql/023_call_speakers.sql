-- People on this call: one row per diarized speaker of a call, with an optional name that was explicitly stated in the call
-- (grounded quote). No voiceprints, no cross-call identity. Idempotent.
BEGIN;
CREATE TABLE IF NOT EXISTS v_pbx_ci_call_speakers (
  uuid uuid primary key,
  domain_uuid uuid not null,
  call_uuid uuid not null,
  speaker_key text not null,
  display_name text,
  name_source text,
  confidence numeric(4,2),
  evidence text,
  evidence_ts numeric(8,1),
  side text,
  channel smallint,
  word_count integer not null default 0,
  seconds numeric(8,1) not null default 0,
  first_ts numeric(8,1),
  last_ts numeric(8,1),
  insert_date timestamptz not null default now(),
  update_date timestamptz not null default now(),
  UNIQUE (call_uuid, speaker_key)
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_speakers_domain_idx ON v_pbx_ci_call_speakers (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_speakers_call_idx ON v_pbx_ci_call_speakers (call_uuid);
COMMIT;
