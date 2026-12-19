-- pbx_call_intel: soft-remove calls from the Review list (restorable).
-- Adds two nullable fields on our own calls table only; no core FusionPBX table is changed.
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS review_removed_at timestamptz;
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS review_removed_by text;
