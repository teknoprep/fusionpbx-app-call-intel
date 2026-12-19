# PBX Call Intelligence for FusionPBX

A standalone FusionPBX add-on (`app/pbx_call_intel`) plus a Python worker that transcribes recorded calls, labels speakers, scores calls against a configurable questionnaire, measures tone and sentiment, extracts call analytics, and provides a web UI for review, reporting, data mining and alerts.

This is an independent project, not part of FusionPBX core. It uses its own `v_pbx_ci_*` tables (declared in `app_config.php`) and never modifies existing FusionPBX tables or recordings.

## Features

- **Transcription with speaker labels** from stereo or mono recordings, with word timestamps and click-to-play quotes.
- **Scoring** against a per-domain questionnaire: yes/no, 1–5 scale, N/A handling, weighted grade (A–F), evidence quotes and review workflow.
- **Tone and sentiment**: per-speaker sentiment per 30-second window, loudness, talk time, interruptions, speaking rate and customer trend.
- **Call insights**: summary, topic, resolution status, issues, action items and outcomes.
- **Review tools**: Needs Agent Review, reviewed/removed states, notes, reviewer agent correction, and HTML review emails.
- **Reports**: filters, KPIs, trends, grade/sentiment distributions, topics, agent performance and low-score queue.
- **Data Mining**: custom questions answered per call, with drill-down reports and Word Score.
- **Word usage rules**: deterministic phrase matching under Questionnaire.
- **Alerts**: low score, negative customer sentiment, categories and unresolved calls.
- **Optional voice profiles** for agents, off by default, built locally from stereo recordings.
- **Optional AI agent identification**, off by default.
- **Retention purge** for the worker's own copies and analysis rows; FusionPBX recordings are never deleted by this app.

## Repository layout

```
app/pbx_call_intel/        FusionPBX PHP app: schema and permissions in app_config.php, menu in app_menu.php
worker/                    Python worker, providers, backfill and maintenance scripts
deploy/                    systemd units, key helper and sudoers rule
tests/                     Mocked worker unit tests and CLI render harness
```

## Requirements

- FusionPBX with call recordings enabled and CDR records available.
- PHP 7.4+ (8.x supported) and the FusionPBX database (PostgreSQL).
- Python 3.8+ with `psycopg2`; `numpy` and `scipy` are needed only for optional voice profiles.
- `ffmpeg` available on the worker host.
- An OpenRouter API key for transcription/scoring/data mining. The key is supplied through an environment variable (default `OPENROUTER_API_KEY`) and is never stored in the database or repository.

## Installation

1. Copy the PHP app into FusionPBX:

   ```bash
   cp -r app/pbx_call_intel /var/www/fusionpbx/app/
   chown -R www-data:www-data /var/www/fusionpbx/app/pbx_call_intel
   find /var/www/fusionpbx/app/pbx_call_intel -type d -exec chmod 755 {} +
   find /var/www/fusionpbx/app/pbx_call_intel -type f -exec chmod 644 {} +
   ```

2. In FusionPBX go to **Advanced → Upgrade** and run **Schema** (creates/updates this app's `v_pbx_ci_*` tables from `$apps[$x]['db']` in `app_config.php`), then run **Menu Defaults** and **Permission Defaults** so the `pbx_call_intel_*` permissions and the AI Call Analysis menu are created from `app_menu.php`. The equivalent CLI commands are:

   ```bash
   php /var/www/fusionpbx/core/upgrade/upgrade.php --schema
   php /var/www/fusionpbx/core/upgrade/upgrade.php --menu default
   php /var/www/fusionpbx/core/upgrade/upgrade.php --permissions default
   ```

   There are no SQL files in this project.

3. Install the worker:

   ```bash
   cp -r worker /opt/pbx_call_intel
   python3 -m venv --system-site-packages /opt/pbx_call_intel/venv
   /opt/pbx_call_intel/venv/bin/pip install psycopg2-binary
   # optional voice profiles:
   /opt/pbx_call_intel/venv/bin/pip install numpy scipy
   ```

   The worker reads database connection details at runtime from `/etc/fusionpbx/config.conf` and writes its own copies under `/var/lib/pbx_call_intel`.

4. Configure the OpenRouter key and start the worker:

   ```bash
   install -d -m 755 /etc/pbx_call_intel
   install -m 600 /dev/null /etc/pbx_call_intel/openrouter.env
   printf 'OPENROUTER_API_KEY=%s\n' "$KEY" > /etc/pbx_call_intel/openrouter.env
   cp deploy/pbx-ci-worker.service /etc/systemd/system/
   systemctl daemon-reload
   systemctl enable --now pbx-ci-worker
   ```

   Optionally install the root-owned key helper and sudoers rule from `deploy/pbx-ci-setkey` / `deploy/pbx-ci-setkey.sudoers` to set the key from the Settings page. The helper accepts no arguments and reads the key from stdin only.

5. Optional retention timer:

   ```bash
   cp deploy/pbx-ci-purge.service deploy/pbx-ci-purge.timer /etc/systemd/system/
   systemctl daemon-reload
   systemctl enable --now pbx-ci-purge.timer
   ```

   `worker/purge.py` is dry-run by default; the timer runs `--execute` and removes only this app's stored copies and analysis rows older than the domain's retention window.

## How it works

- FusionPBX records calls; the worker discovers CDR/recording pairs, keeps a local 16 kHz copy, transcribes with word timestamps, computes local tone/channel metrics, scores with the configured model, and stores results in `v_pbx_ci_*` tables.
- Calls shorter than 60 seconds are skipped. Internal calls are identified by extension or the domain's internal-number list and are not scored.
- The worker is safe to run on multiple nodes against one database: it uses advisory locks and atomic state changes.
- AI providers sit behind `worker/providers/openrouter.py`; model names and the monthly spend cap are domain settings.
- The PHP pages call `check_auth.php` and use the `pbx_call_intel_*` permissions declared in `app_config.php` (`$apps[$x]['permissions']`).

## Main pages

- **Calls** — searchable/filterable call list with scores, grades, summaries and sentiment.
- **Call Details** — notes, metadata, scorecard with evidence, sentiment, loudness, people on the call and transcript.
- **Review** — To review / Needs Agent Review / Reviewed / Removed queues, with bulk and per-call actions.
- **Reports** — KPIs, trends, distributions, topics and agent performance.
- **Data Mining** — Data Mining Reports, drill-down answer pages and Word Score.
- **Alerts** — low-score, negative-sentiment and category alerts.
- **Questionnaire** — scoring Questions, Word usage rules and Data Mining Questions.
- **Voice profiles** — optional local agent voiceprint management.
- **Settings** — models, retention, caps, internal numbers and feature switches.
- **Audit** — read-only audit log.

## Tests

```bash
python3 -m unittest discover -s tests -p 'test_*.py'
```

The worker tests use mocked providers and need `psycopg2` installed (as in the worker environment). `tests/render.php` is a CLI harness for rendering pages against an installed FusionPBX webroot when testing locally.

## Data and privacy notes

- Audio and transcripts are processed by the configured AI provider; review your provider's data-handling settings before enabling a domain.
- The app keeps its own audio copies under `/var/lib/pbx_call_intel`; the purge job only removes those copies and the app's own rows.
- Secrets are read from FusionPBX config and the worker environment; they are not stored in the database, repository or logs.
- Voice profiles and AI agent identification are disabled by default.
