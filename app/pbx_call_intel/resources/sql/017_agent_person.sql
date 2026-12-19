-- Optional per-domain AI identification of the real agent person (off by default). Idempotent; only our own v_pbx_ci_* tables.
ALTER TABLE v_pbx_ci_settings ADD COLUMN IF NOT EXISTS agent_person_ai boolean NOT NULL DEFAULT false;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_person text;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_person_source text;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_person_confidence numeric;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_person_evidence text;
