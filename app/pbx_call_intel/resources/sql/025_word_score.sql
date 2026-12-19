-- Word / phrase usage scoring: per-domain rules, one deterministic result per (call, rule). No AI. Idempotent.
BEGIN;
CREATE TABLE IF NOT EXISTS v_pbx_ci_word_rules (
  uuid uuid primary key,
  domain_uuid uuid not null,
  name text not null,
  phrases jsonb not null default '[]'::jsonb,
  scope text not null default 'agent',
  used_points numeric(5,1) not null default 0,
  weight numeric(8,2) not null default 1,
  enabled boolean not null default true,
  insert_date timestamptz not null default now(),
  update_date timestamptz not null default now()
);
CREATE TABLE IF NOT EXISTS v_pbx_ci_word_results (
  uuid uuid primary key,
  domain_uuid uuid not null,
  call_uuid uuid not null,
  rule_uuid uuid not null,
  used boolean not null default false,
  hit_count integer not null default 0,
  hits jsonb not null default '[]'::jsonb,
  points numeric(5,1) not null,
  weight numeric(8,2) not null,
  applicable boolean not null default true,
  rule_update_date timestamptz,
  insert_date timestamptz not null default now(),
  update_date timestamptz not null default now(),
  UNIQUE (call_uuid, rule_uuid)
);
ALTER TABLE v_pbx_ci_word_results ADD COLUMN IF NOT EXISTS applicable boolean not null default true;
CREATE INDEX IF NOT EXISTS v_pbx_ci_word_rules_domain_idx ON v_pbx_ci_word_rules (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_word_results_domain_idx ON v_pbx_ci_word_results (domain_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_word_results_call_idx ON v_pbx_ci_word_results (call_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_word_results_rule_idx ON v_pbx_ci_word_results (rule_uuid);
COMMIT;
