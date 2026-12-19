-- pbx_call_intel: review tools (Needs Agent Review flag, per-call notes). Only our own v_pbx_ci_* tables; idempotent.
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS agent_review_at timestamptz;
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS agent_review_by text;

CREATE TABLE IF NOT EXISTS v_pbx_ci_call_notes (
	uuid uuid PRIMARY KEY,
	domain_uuid uuid,
	call_uuid uuid,
	note text NOT NULL,
	author text,
	insert_date timestamptz DEFAULT now(),
	update_date timestamptz DEFAULT now()
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_notes_domain_idx ON v_pbx_ci_call_notes (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_notes_call_idx ON v_pbx_ci_call_notes (call_uuid);
