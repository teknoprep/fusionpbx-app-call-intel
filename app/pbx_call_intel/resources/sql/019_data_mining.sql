-- Data Mining: per-domain questions with allowed answers, and one answer per (question, call). Idempotent.
BEGIN;
CREATE TABLE IF NOT EXISTS v_pbx_ci_dm_questions (
  uuid uuid primary key,
  domain_uuid uuid not null,
  question text not null,
  answers jsonb not null default '[]'::jsonb,
  enabled boolean not null default true,
  insert_date timestamptz not null default now(),
  update_date timestamptz not null default now()
);
CREATE TABLE IF NOT EXISTS v_pbx_ci_dm_answers (
  uuid uuid primary key,
  domain_uuid uuid not null,
  question_uuid uuid not null,
  call_uuid uuid not null,
  answer text,
  evidence jsonb,
  reason text,
  model text,
  flags jsonb default '[]'::jsonb,
  insert_date timestamptz not null default now(),
  update_date timestamptz not null default now(),
  UNIQUE (question_uuid, call_uuid)
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_dm_questions_domain_idx ON v_pbx_ci_dm_questions (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_dm_answers_domain_idx ON v_pbx_ci_dm_answers (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_dm_answers_call_idx ON v_pbx_ci_dm_answers (call_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_dm_answers_question_idx ON v_pbx_ci_dm_answers (question_uuid);
COMMIT;
