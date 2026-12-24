<?php
// Shared helpers for pbx_call_intel pages. All DB access uses bound parameters.

const PCI_DATA_ROOT = '/var/lib/pbx_call_intel';

function pci_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function pci_uuid() {
	$d = random_bytes(16);
	$d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
	$d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
	return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function pci_is_uuid($v) { return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1; }

function pci_audit($database, $domain_uuid, $action, $object, $detail = []) {
	$actor = $_SESSION['username'] ?? 'unknown';
	$database->execute(
		"insert into v_pbx_ci_audit (uuid, domain_uuid, actor, action, object, detail, insert_date, update_date) values (:u, :d, :a, :ac, :o, cast(:det as jsonb), now(), now())",
		['u' => pci_uuid(), 'd' => $domain_uuid, 'a' => $actor, 'ac' => $action, 'o' => $object, 'det' => json_encode($detail)]
	);
}

function pci_settings($database, $domain_uuid) {
	$row = $database->select("select * from v_pbx_ci_settings where domain_uuid = :d", ['d' => $domain_uuid], 'row');
	if (empty($row)) {
		$database->execute("insert into v_pbx_ci_settings (uuid, domain_uuid, enabled, min_duration_s, retention_days, transcribe_model_primary, transcribe_model_secondary, score_model_primary, score_model_secondary, api_key_ref, monthly_cost_cap_usd, agent_channel, internal_numbers, voice_profiles_enabled, voice_match_threshold, voice_min_samples, agent_person_ai, insert_date, update_date)
			values (:u, :d, false, 60, 90, :tp, :ts, :sp, :ss, :ak, 0, 0, :inn, false, 0.80, 3, false, now(), now())",
			['u' => pci_uuid(), 'd' => $domain_uuid, 'tp' => 'nvidia/nemotron-3.5-transcribe', 'ts' => 'deepgram/nova-3', 'sp' => 'anthropic/claude-haiku-5.5', 'ss' => '', 'ak' => 'OPENROUTER_API_KEY', 'inn' => '']);
		$row = $database->select("select * from v_pbx_ci_settings where domain_uuid = :d", ['d' => $domain_uuid], 'row');
	}
	return $row;
}

function pci_default_questionnaire() {
	return [
		'name' => 'Default call quality',
		'questions' => [
			['id' => 'greeting', 'text' => 'Did the agent greet the customer and identify themselves and the company?', 'type' => 'yes_no', 'weight' => 1,
				'guidance' => 'Yes if the agent greets the caller AND states their own name and the company name near the start of the live conversation. A greeting from an automated attendant or IVR does not count. On a callback or return call to someone who already knows the agent (for example the agent says "It\'s Chris again" or the customer says "it\'s ... again"), stating the agent\'s own name is enough even when the company name is not repeated, because the customer already knows who they are speaking with. No if the name is missing, or the company is missing on a first-time call.'],
			['id' => 'need', 'text' => 'Did the agent identify the customer need or reason for the call?', 'type' => 'yes_no', 'weight' => 2,
				'guidance' => 'Yes if the agent asks about, or clearly restates, what the caller needs and the call then addresses that need. No if the agent never finds out why the customer called or works on the wrong problem.'],
			['id' => 'understanding', 'text' => 'Did the agent show understanding of the issue and non-interruptive assistance?', 'type' => 'scale_1_5', 'weight' => 1.5,
				'guidance' => '1 = dismissive, rushed or interrupts the customer. 2 = minimal or scripted acknowledgement only, little attention. 3 = polite but passive: brief acknowledgements, does not really engage with the concern. 4 = good service: listens without interrupting, acknowledges the concern and responds helpfully. 5 = strong service: consistently attentive and patient, clearly acknowledges the concern and reassures or follows through.'],
			['id' => 'resolution', 'text' => 'Was the issue resolved or a clear next step agreed?', 'type' => 'yes_no', 'weight' => 3,
				'guidance' => 'Yes if the problem is fixed on the call, or the agent states a concrete next step with an owner or a time (for example a ticket, a callback or a transfer that is confirmed). No if the call ends with the issue open and nothing agreed.'],
			['id' => 'closing', 'text' => 'Did the agent summarise and close the call politely?', 'type' => 'yes_no', 'weight' => 1,
				'guidance' => 'Yes if the agent recaps what was done or agreed, asks if anything else is needed, and ends courteously (thanks, goodbye). No if the call just stops or ends abruptly.'],
		],
	];
}

function pci_seed_questionnaire($database, $domain_uuid) {
	$n = $database->select("select count(*) from v_pbx_ci_questionnaires where domain_uuid = :d", ['d' => $domain_uuid], 'column');
	if ((int)$n === 0) {
		$q = pci_default_questionnaire();
		$database->execute("insert into v_pbx_ci_questionnaires (uuid, domain_uuid, name, definition, enabled, insert_date, update_date) values (:u, :d, :n, cast(:j as jsonb), true, now(), now())",
			['u' => pci_uuid(), 'd' => $domain_uuid, 'n' => $q['name'], 'j' => json_encode($q)]);
	}
}

function pci_nav($active) {
	$tabs = [
		'calls.php' => ['Calls', 'pbx_call_intel_view'],
		'review.php' => ['Review', 'pbx_call_intel_view'],
		'reports.php' => ['Reports', 'pbx_call_intel_view'],
		'data_mining_reports.php' => ['Data Mining', 'pbx_call_intel_view'],
		'alerts.php' => ['Alerts', 'pbx_call_intel_view'],
		'settings.php' => ['Settings', 'pbx_call_intel_settings_edit'],
		'questionnaire.php' => ['Questionnaire', 'pbx_call_intel_view'],
		'voice_profiles.php' => ['Voice profiles', 'pbx_call_intel_voice_profile_view'],
		'audit.php' => ['Audit', 'pbx_call_intel_audit_view'],
	];
	$out = '<nav class="ci-nav" aria-label="Call Intelligence">';
	foreach ($tabs as $file => [$label, $perm]) {
		if (!permission_exists($perm)) continue;
		$out .= '<a href="' . pci_h($file) . '"' . ($file === $active ? ' class="ci-active" aria-current="page"' : '') . '>' . pci_h($label) . '</a>';
	}
	return $out . '</nav>';
}

// Data Mining sub-tabs (reports only; the questions editor lives under Questionnaire)
function pci_dm_nav($active) {
	$tabs = ['data_mining_reports.php' => 'Data Mining Reports', 'word_score.php' => 'Word Score'];
	$out = '<nav class="ci-nav ci-subnav" aria-label="Data Mining">';
	foreach ($tabs as $file => $label) {
		$out .= '<a href="' . pci_h($file) . '"' . ($file === $active ? ' class="ci-active" aria-current="page"' : '') . '>' . pci_h($label) . '</a>';
	}
	return $out . '</nav>';
}

// Questionnaire sub-tabs; $active is questionnaire.php or word_usage.php
function pci_questionnaire_nav($active) {
	$tabs = ['questionnaire.php' => 'Questions', 'word_usage.php' => 'Word usage', 'data_mining.php' => 'Data Mining Questions'];
	$out = '<nav class="ci-nav ci-subnav" aria-label="Questionnaire">';
	foreach ($tabs as $file => $label) {
		$out .= '<a href="' . pci_h($file) . '"' . ($file === $active ? ' class="ci-active" aria-current="page"' : '') . '>' . pci_h($label) . '</a>';
	}
	return $out . '</nav>';
}

/** word rule names for score items: [rule uuid => name] of a domain (enabled or not) */
function pci_word_rule_names($database, $domain_uuid) {
	$out = [];
	$rows = $database->select("select uuid, name from v_pbx_ci_word_rules where domain_uuid = :d", ['d' => $domain_uuid], 'all');
	foreach (is_array($rows) ? $rows : [] as $r) $out[strtolower((string)$r['uuid'])] = (string)$r['name'];
	return $out;
}

/** label for a score item key: 'word:<uuid>' -> rule name (or 'Word rule (deleted)'), others unchanged ucfirst */
function pci_item_label($key, $word_names) {
	$key = (string)$key;
	if (strpos($key, 'word:') === 0) return $word_names[strtolower(substr($key, 5))] ?? 'Word rule (removed)';
	return ucfirst($key);
}

/** parse "a, b\nc d" -> [list, error|null]: split on commas / newlines, trim, dedupe case-insensitive, max 100 phrases of 100 chars */
function pci_parse_phrases($raw) {
	$out = []; $seen = [];
	foreach (preg_split('/[\r\n,]+/', (string)$raw) as $p) {
		$p = trim(preg_replace('/\s+/u', ' ', $p));
		if ($p === '') continue;
		if (mb_strlen($p) > 100) return [[], 'each word or phrase may be at most 100 characters'];
		$k = mb_strtolower($p);
		if (isset($seen[$k])) continue;
		$seen[$k] = true; $out[] = $p;
	}
	if (!$out) return [[], 'give at least one word or phrase'];
	if (count($out) > 100) return [$out, 'at most 100 words or phrases'];
	return [$out, null];
}

/** recompute total_score / grade of the given score uuids from ALL their score items (weighted mean of applicable items); reviewed fields untouched */
function pci_recompute_scores($database, $domain_uuid, $score_uuids) {
	foreach ($score_uuids as $su) {
		$a = $database->select("select coalesce(sum(weight * points), 0) num, coalesce(sum(weight), 0) den, count(*) n from v_pbx_ci_score_items
			where score_uuid = :s and applicable and points is not null", ['s' => $su], 'row');
		$tot = (is_array($a) && (float)$a['den'] > 0) ? round((float)$a['num'] / (float)$a['den'], 1) : null;
		$g = $tot === null ? null : ($tot >= 90 ? 'A' : ($tot >= 80 ? 'B' : ($tot >= 70 ? 'C' : ($tot >= 60 ? 'D' : 'F'))));
		$database->execute("update v_pbx_ci_scores set total_score = :t, grade = :g, update_date = now() where uuid = :s and domain_uuid = :d",
			['t' => $tot, 'g' => $g, 's' => $su, 'd' => $domain_uuid]);
	}
}

/** "Yes\nNo\nUnclear" -> ['Yes','No','Unclear'] (one per line; trimmed, empty dropped, case-insensitive dedupe, max 80 chars each). Returns [list, error|null]; 2..12 answers required. */
function pci_dm_parse_answers($raw) {
	$out = []; $seen = [];
	foreach (preg_split('/\r\n|\r|\n/', (string)$raw) as $a) {
		$a = trim(preg_replace('/\s+/u', ' ', $a));
		if ($a === '') continue;
		if (mb_strlen($a) > 80) return [[], 'each allowed answer may be at most 80 characters'];
		$k = mb_strtolower($a);
		if (isset($seen[$k])) continue;
		$seen[$k] = true; $out[] = $a;
	}
	if (count($out) < 2) return [$out, 'give at least 2 different allowed answers, one per line'];
	if (count($out) > 12) return [$out, 'at most 12 allowed answers'];
	return [$out, null];
}

function pci_fmt_time($s) { $s = (int)$s; return sprintf('%d:%02d', intdiv($s, 60), $s % 60); }

// One scoped stylesheet (resources/pca.css, every class prefixed .ci-). Versioned by mtime so a deploy is picked up at once.
function pci_css() {
	$f = __DIR__ . '/pca.css';
	return '<link rel="stylesheet" href="resources/pca.css?v=' . (is_file($f) ? (int)filemtime($f) : 0) . '">';
}

// Page frame: grey canvas, title, tab nav. Close with pci_page_close().
function pci_page_open($active, $title, $sub = '') {
	return pci_css() . '<div class="ci-page"><div class="ci-head"><h1>' . pci_h($title) . '</h1>' . ($sub !== '' ? '<div class="ci-sub">' . $sub . '</div>' : '') . '</div>' . pci_nav($active);
}
function pci_page_close() { return '</div>'; }

/** card with an H2 header; $body is trusted HTML (already escaped by the caller). $cls e.g. 'ci-c4' */
function pci_card($title, $body, $cls = 'ci-c12', $actions = '') {
	return '<section class="ci-card ' . pci_h($cls) . '"><div class="ci-card-h"><h2>' . pci_h($title) . '</h2>' . $actions . '</div><div class="ci-card-b">' . $body . '</div></section>';
}
function pci_kv($label, $valueHtml) { return '<div class="ci-kvi"><div class="ci-k">' . pci_h($label) . '</div><div class="ci-v">' . $valueHtml . '</div></div>'; }
function pci_tag($text, $cls = '', $title = '') { return '<span class="ci-tag' . ($cls !== '' ? ' ' . pci_h($cls) : '') . '"' . ($title !== '' ? ' title="' . pci_h($title) . '"' : '') . '>' . pci_h($text) . '</span>'; }

// "90" or "1:30" -> seconds; null when empty/invalid
function pci_parse_dur($v) {
	$v = trim((string)$v);
	if ($v === '') return null;
	if (preg_match('/^(\d+):([0-5]?\d)$/', $v, $m)) return (int)$m[1] * 60 + (int)$m[2];
	return ctype_digit($v) ? (int)$v : null;
}

function pci_grade_badge($grade, $cls = '') {
	if ($grade === null || $grade === '') return '<span class="ci-muted">&ndash;</span>';
	$g = in_array($grade, ['A', 'B', 'C', 'D', 'F'], true) ? $grade : 'F';
	return '<span class="ci-grade ci-grade-' . $g . ($cls !== '' ? ' ' . pci_h($cls) : '') . '" title="Grade ' . $g . '">' . pci_h($grade) . '</span>';
}

// ---- IVR prompts before the first agent word (same rules as worker/dsp.py ivr_prefix_flags) ----
function pci_ivr_phrase($text) {
	return preg_match('/thanks? you for calling|thanks for calling|\bpress (?:one|two|three|four|five|six|seven|eight|nine|zero|star|pound|\d)\b|\bpressed\b|\btransferred\b|hold music|please hold|\bwelcome to\b|main menu|enter the extension|\bfor [a-z ]{1,40},? press\b/i', str_replace('-', ' ', (string)$text)) === 1;
}
function pci_is_bracket($w) { $t = trim((string)($w['w'] ?? '')); return $t !== '' && $t[0] === '[' && substr($t, -1) === ']'; }
/** $words: transcript words; $roles: per word 'agent'/'customer'/'ivr'/null. -> bool per word: contiguous IVR-phrase sentences before the first agent word,
 *  whatever the speaker cluster. Sentences end on . ? ! or a gap over 1.5 s. No agent word -> nothing flagged. */
function pci_ivr_flags($words, $roles) {
	$n = count($words); $out = array_fill(0, $n, false);
	$first = null;
	for ($i = 0; $i < $n; $i++) { if (($roles[$i] ?? null) === 'agent' && !pci_is_bracket($words[$i])) { $first = $i; break; } }
	if ($first === null) return $out;
	$sents = []; $cur = [];
	for ($i = 0; $i < $first; $i++) {
		if ($cur) { $l = $words[end($cur)]; if ((float)($words[$i]['s'] ?? 0) - (float)($l['e'] ?? $l['s'] ?? 0) > 1.5) { $sents[] = $cur; $cur = []; } }
		$cur[] = $i;
		if (preg_match('/[.?!]+["\')\]]*$/', trim((string)($words[$i]['w'] ?? '')))) { $sents[] = $cur; $cur = []; }
	}
	if ($cur) $sents[] = $cur;
	$hit = [];
	foreach ($sents as $k => $sn) { $t = ''; foreach ($sn as $i) $t .= ' ' . ($words[$i]['w'] ?? ''); if (pci_ivr_phrase($t)) $hit[] = $k; }
	if (!$hit) return $out;
	$last = end($hit);
	while ($last + 1 < count($sents)) { $all = true; foreach ($sents[$last + 1] as $i) { if (!pci_is_bracket($words[$i])) { $all = false; break; } } if (!$all) break; $last++; }
	for ($k = $hit[0]; $k <= $last; $k++) foreach ($sents[$k] as $i) $out[$i] = true;
	return $out;
}

const PCI_GRADE_NOTE = 'Score = weighted average of the applicable questions (weights are set in the Questionnaire); N/A questions drop out. Grade A 90-100, B 80-89, C 70-79, D 60-69, F under 60.';
