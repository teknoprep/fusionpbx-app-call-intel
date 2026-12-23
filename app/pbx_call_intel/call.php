<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$id = $_GET['id'] ?? '';
	if (!pci_is_uuid($id)) { echo "invalid id"; exit; }

	$call = $database->select("select * from v_pbx_ci_calls where uuid = :id and domain_uuid = :d", ['id' => $id, 'd' => $domain_uuid], 'row');
	if (empty($call)) { echo "not found"; exit; }
	// ---- mark as internal / external (exceptions to the automatic rule)
	if (!empty($_POST)) {
		$token = new token;
		if (!permission_exists('pbx_call_intel_review')) { message::add('Not allowed', 'negative'); header('Location: call.php?id=' . urlencode($id)); exit; }
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: call.php?id=' . urlencode($id)); exit; }
		$mark = $_POST['mark'] ?? '';
		if ($mark === 'internal') {
			$database->execute("delete from v_pbx_ci_score_items where call_uuid = :c", ['c' => $id]);
			$database->execute("delete from v_pbx_ci_scores where call_uuid = :c", ['c' => $id]);
			$database->execute("delete from v_pbx_ci_alerts where call_uuid = :c", ['c' => $id]);
			$database->execute("update v_pbx_ci_calls set internal = true, internal_override = true, status = case when status = 'skipped' then status else 'internal' end, update_date = now() where uuid = :c", ['c' => $id]);
			pci_audit($database, $domain_uuid, 'call_mark_internal', 'v_pbx_ci_calls:' . $id, ['was_internal' => ($call['internal'] === true || $call['internal'] === 't')]);
			message::add('Marked as internal: the call is no longer scored or counted in reports');
		} elseif ($mark === 'external') {
			$has_tr = (int)$database->select("select count(*) from v_pbx_ci_transcripts where call_uuid = :c", ['c' => $id], 'column') > 0;
			$database->execute("update v_pbx_ci_calls set internal = false, internal_override = false, update_date = now() where uuid = :c", ['c' => $id]);
			if ($call['status'] === 'internal') {
				$st = ((float)$call['duration_s'] < 60) ? 'skipped' : ($has_tr ? 'transcribed' : 'queued');
				$database->execute("update v_pbx_ci_calls set status = :s, error = :e where uuid = :c", ['s' => $st, 'e' => $st === 'skipped' ? 'shorter than 60s' : null, 'c' => $id]);
			}
			pci_audit($database, $domain_uuid, 'call_mark_external', 'v_pbx_ci_calls:' . $id, ['was_internal' => ($call['internal'] === true || $call['internal'] === 't')]);
			message::add('Marked as external: the worker will score the call shortly');
		} elseif ($mark === 'reviewed') {
			$sc = $database->select("select s.uuid, s.reviewed_at from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
				where s.call_uuid = :c and s.domain_uuid = :d and c.domain_uuid = :d and c.status = 'done' and c.review_removed_at is null order by s.insert_date desc limit 1", ['c' => $id, 'd' => $domain_uuid], 'row');
			if (empty($sc['uuid'])) { message::add('No scored call to mark reviewed', 'negative'); }
			elseif (!empty($sc['reviewed_at'])) { message::add('Already reviewed'); }
			else {
				$by = $_SESSION['username'] ?? 'unknown';
				$database->execute("update v_pbx_ci_scores set reviewed_at = now(), reviewed_by = :by, update_date = now() where uuid = :u and domain_uuid = :d and reviewed_at is null",
					['by' => $by, 'u' => $sc['uuid'], 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'review_mark', 'v_pbx_ci_scores:' . $sc['uuid'], ['call' => $id, 'reviewed_by' => $by]);
				message::add('Marked reviewed');
			}
			if (!empty($call['agent_review_at'])) {   // marking reviewed takes the call out of Needs Agent Review
				$database->execute("update v_pbx_ci_calls set agent_review_at = null, agent_review_by = null, update_date = now() where uuid = :c and domain_uuid = :d", ['c' => $id, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'review_agent_clear', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'cleared_by' => $_SESSION['username'] ?? 'unknown', 'via' => 'mark_reviewed']);
			}
		} elseif ($mark === 'needs_agent_review') {
			$is_int = ($call['internal'] === true || $call['internal'] === 't');
			if ($is_int || $call['status'] !== 'done' || !empty($call['review_removed_at'])) { message::add('Only finished external calls can be flagged for agent review', 'negative'); }
			elseif (!empty($call['agent_review_at'])) { message::add('Already flagged for agent review'); }
			else {
				$by = $_SESSION['username'] ?? 'unknown';
				$database->execute("update v_pbx_ci_calls set agent_review_at = now(), agent_review_by = :by, update_date = now() where uuid = :c and domain_uuid = :d and agent_review_at is null", ['by' => $by, 'c' => $id, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'review_needs_agent', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'flagged_by' => $by]);
				message::add('Marked as needing agent review');
			}
		} elseif ($mark === 'clear_agent_review') {
			if (empty($call['agent_review_at'])) { message::add('Not flagged for agent review'); }
			else {
				$by = $_SESSION['username'] ?? 'unknown';
				$database->execute("update v_pbx_ci_calls set agent_review_at = null, agent_review_by = null, update_date = now() where uuid = :c and domain_uuid = :d and agent_review_at is not null", ['c' => $id, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'review_agent_clear', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'cleared_by' => $by]);
				message::add('Cleared agent review');
			}
		} elseif ($mark === 'add_note') {
			$note = trim((string)($_POST['note'] ?? ''));
			$len = mb_strlen($note);
			if ($len === 0) { message::add('Note is empty', 'negative'); }
			elseif ($len > 4000) { message::add('Note is too long (max 4000 characters)', 'negative'); }
			else {
				$by = $_SESSION['username'] ?? 'unknown'; $nid = pci_uuid();
				$database->execute("insert into v_pbx_ci_call_notes (uuid, domain_uuid, call_uuid, note, author, insert_date, update_date) values (:u, :d, :c, :n, :a, now(), now())", ['u' => $nid, 'd' => $domain_uuid, 'c' => $id, 'n' => $note, 'a' => $by]);
				pci_audit($database, $domain_uuid, 'call_note_add', 'v_pbx_ci_call_notes:' . $nid, ['call' => $id, 'author' => $by, 'length' => $len]);
				message::add('Note added');
			}
		} elseif ($mark === 'change_agent') {
			$new_ext = trim((string)($_POST['agent_extension'] ?? ''));
			$er = $new_ext === '' ? [] : $database->select("select extension_uuid, extension, effective_caller_id_name, description from v_extensions where domain_uuid = :d and extension = :e limit 1", ['d' => $domain_uuid, 'e' => $new_ext], 'row');
			if (empty($er['extension'])) { message::add('Extension not found in this domain', 'negative'); }
			else {
				$by = $_SESSION['username'] ?? 'unknown';
				$label = trim((string)$er['effective_caller_id_name']); if ($label === '') $label = trim((string)$er['description']); if ($label === '') $label = (string)$er['extension'];
				$database->execute("update v_pbx_ci_calls set agent_extension = :e, agent_extension_uuid = :eu, agent_source = 'manual', update_date = now() where uuid = :c and domain_uuid = :d",
					['e' => $er['extension'], 'eu' => $er['extension_uuid'], 'c' => $id, 'd' => $domain_uuid]);
				$database->execute("update v_pbx_ci_scores set agent_extension = :e, update_date = now() where call_uuid = :c and domain_uuid = :d", ['e' => $er['extension'], 'c' => $id, 'd' => $domain_uuid]);
				$database->execute("update v_pbx_ci_transcripts set agent_label = :l, agent_label_source = 'manual', agent_spoken_name = null, agent_person = null, agent_person_source = null,
					agent_person_confidence = null, agent_person_evidence = null, update_date = now() where call_uuid = :c and domain_uuid = :d", ['l' => $label, 'c' => $id, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'call_agent_change', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'old' => $call['agent_extension'], 'new' => $er['extension'], 'by' => $by]);
				message::add('Agent changed to ' . $label . ' (' . $er['extension'] . '): reports and scores updated');
			}
		} elseif ($mark === 'assign_agent') {
			$by = $_SESSION['username'] ?? 'unknown';
			$ltr = $database->select("select uuid, agent_person from v_pbx_ci_transcripts where call_uuid = :c and domain_uuid = :d order by insert_date desc limit 1", ['c' => $id, 'd' => $domain_uuid], 'row');
			$pu = is_string($_POST['person_uuid'] ?? '') ? trim($_POST['person_uuid']) : '';
			if (empty($ltr['uuid'])) { message::add('No transcript for this call', 'negative'); }
			elseif ($pu === '') {
				$database->execute("update v_pbx_ci_transcripts set agent_person = null, agent_person_source = 'manual_clear', agent_person_confidence = null, agent_person_evidence = '[]', agent_person_extension = null, update_date = now() where uuid = :u",
					['u' => $ltr['uuid']]);
				$database->execute("update v_pbx_ci_calls set person_uuid = null, person_confidence = null, person_source = 'manual', update_date = now() where uuid = :c and domain_uuid = :d", ['c' => $id, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'call_agent_person_clear', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'old' => $ltr['agent_person'] ?? null, 'by' => $by]);
				message::add('Agent assignment cleared');
			} else {
				$pr = pci_is_uuid($pu) ? $database->select("select uuid, name from v_pbx_ci_people where uuid = :u and domain_uuid = :d and merged_into is null limit 1", ['u' => $pu, 'd' => $domain_uuid], 'row') : [];
				if (empty($pr['uuid'])) { message::add('Person not found in this domain', 'negative'); }
				else {
					$pext = $database->select("select extension from v_pbx_ci_extension_people where domain_uuid = :d and person_uuid = :u and source = 'manual' order by extension limit 1", ['d' => $domain_uuid, 'u' => $pr['uuid']], 'column');
					$pext = trim((string)$pext);
					if ($pext === '') {
						$pext = $database->select("select extension from v_extensions where domain_uuid = :d and lower(btrim(effective_caller_id_name)) = lower(btrim(:n)) order by extension limit 1", ['d' => $domain_uuid, 'n' => $pr['name']], 'column');
						$pext = trim((string)$pext);
					}
					$database->execute("update v_pbx_ci_transcripts set agent_person = :n, agent_person_source = 'manual', agent_person_confidence = 1.0, agent_person_evidence = '[]', agent_person_extension = :e, update_date = now() where uuid = :u",
						['n' => $pr['name'], 'e' => $pext !== '' ? $pext : null, 'u' => $ltr['uuid']]);
					$database->execute("update v_pbx_ci_calls set person_uuid = :p, person_source = 'manual', person_confidence = 1.0, update_date = now() where uuid = :c and domain_uuid = :d",
						['p' => $pr['uuid'], 'c' => $id, 'd' => $domain_uuid]);
					$oldnm = trim((string)($ltr['agent_person'] ?? ''));
					if ($oldnm !== '' && strcasecmp($oldnm, (string)$pr['name']) !== 0) $database->execute("update v_pbx_ci_call_speakers set display_name = :n, name_source = 'assigned', confidence = 1.0, evidence = 'Assigned on call page', update_date = now() where call_uuid = :c and domain_uuid = :d and lower(btrim(coalesce(display_name, ''))) = lower(btrim(:o))", ['n' => $pr['name'], 'c' => $id, 'd' => $domain_uuid, 'o' => $oldnm]);
					pci_audit($database, $domain_uuid, 'call_agent_person_assign', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'old' => $ltr['agent_person'] ?? null, 'new' => $pr['name'], 'extension' => $pext, 'by' => $by]);
					message::add('Assigned to ' . $pr['name']);
				}
			}
		}
		header('Location: call.php?id=' . urlencode($id)); exit;
	}
	$one = function ($sql) use ($database, $id) { $r = $database->select($sql, ['id' => $id], 'row'); return is_array($r) ? $r : []; };
	$all = function ($sql) use ($database, $id) { $r = $database->select($sql, ['id' => $id], 'all'); return is_array($r) ? $r : []; };
	$tr = $one("select * from v_pbx_ci_transcripts where call_uuid = :id order by insert_date desc limit 1");
	$spk_rows = []; foreach ($all("select * from v_pbx_ci_call_speakers where call_uuid = :id order by first_ts, speaker_key") as $sr) $spk_rows[(string)$sr['speaker_key']] = $sr;
	$notes = $all("select note, author, insert_date from v_pbx_ci_call_notes where call_uuid = :id order by insert_date desc");
	$tone = $one("select * from v_pbx_ci_tone where call_uuid = :id order by insert_date desc limit 1");
	$score = $one("select * from v_pbx_ci_scores where call_uuid = :id order by insert_date desc limit 1");
	$ins = $one("select * from v_pbx_ci_insights where call_uuid = :id limit 1");
	$sq = $one("select * from v_pbx_ci_sentiment_q where call_uuid = :id limit 1");
	$cats = $all("select name, alert, match_count, matches from v_pbx_ci_call_categories where call_uuid = :id order by name");
	$sent = $all("select speaker, t_start, t_end, score, label from v_pbx_ci_sentiment where call_uuid = :id order by t_start");

	$ci_settings = pci_settings($database, $domain_uuid);
	$items = $score ? $database->select("select * from v_pbx_ci_score_items where score_uuid = :s", ['s' => $score['uuid']], 'all') : [];
	if (!is_array($items)) $items = [];
	$qdef = [];
	if ($score && pci_is_uuid($score['questionnaire_uuid'] ?? '')) {
		$qd = $database->select("select definition from v_pbx_ci_questionnaires where uuid = :u and domain_uuid = :d", ['u' => $score['questionnaire_uuid'], 'd' => $domain_uuid], 'column');
		$qd = json_decode((string)$qd, true);
		foreach (($qd['questions'] ?? []) as $qq) { if (is_array($qq) && isset($qq['id'])) $qdef[(string)$qq['id']] = (string)($qq['text'] ?? ''); }
	}
	$word_names = pci_word_rule_names($database, $domain_uuid);
	$agent_name = $database->select("select effective_caller_id_name from v_extensions where domain_uuid = :d and extension = :e limit 1", ['d' => $domain_uuid, 'e' => $call['agent_extension']], 'column');

	$cdr = $database->select("select caller_id_name, caller_id_number, caller_destination, destination_number, direction from v_xml_cdr where xml_cdr_uuid = :x", ['x' => $call['xml_cdr_uuid']], 'row');
	$cust_name = 'Customer';
	$cn = trim((string)($cdr['caller_id_name'] ?? ''));
	if (($cdr['direction'] ?? '') === 'inbound' && $cn !== '' && preg_match('/[A-Za-z]{2}/', $cn) && !preg_match('/^[\d\s()+\-.]+$/', $cn)) $cust_name = $cn;
	if (trim((string)$agent_name) === '') $agent_name = $database->select("select description from v_extensions where domain_uuid = :d and extension = :e limit 1", ['d' => $domain_uuid, 'e' => $call['agent_extension']], 'column');
	$ext = trim((string)$call['agent_extension']); $ext_suffix = $ext !== '' ? ' (' . $ext . ')' : ''; $agent_ext_suffix = $ext_suffix;
	$agent_disp = trim((string)$agent_name) !== '' ? trim($agent_name) : ($ext !== '' ? 'Agent ' . $ext : 'Agent');
	$is_internal = ($call['internal'] === true || $call['internal'] === 't');
	// stored per-call agent label (worker/agent_label.py): the greeting name wins over a wrong extension guess; 'extension' keeps the old "Name (ext)" display
	$al_src = (string)($tr['agent_label_source'] ?? ''); $al_name = trim((string)($tr['agent_label'] ?? ''));
	$al_use = !$is_internal && $al_name !== '';
	$al_plain = $al_use && in_array($al_src, ['spoken_known', 'neutral'], true);   // not the extension's own person: no "(ext)" suffix
	if ($al_use) $agent_disp = $al_name;

	$words = (!empty($tr['words'])) ? json_decode($tr['words'], true) : [];
	$smap = (!empty($tr['speaker_map'])) ? json_decode($tr['speaker_map'], true) : [];
	if (!is_array($words)) $words = [];
	if (!is_array($smap)) $smap = [];
	$can_play = permission_exists('pbx_call_intel_audio_play') && !empty($call['local_path']);
	$jd = function ($v) { $x = is_string($v) ? json_decode($v, true) : null; return is_array($x) ? $x : []; };

	// questionnaire items, in questionnaire order
	$res = $score ? (json_decode($score['result'] ?? '{}', true) ?: []) : [];
	if ($score && !$items && !empty($res['answers'])) { // calls scored before the item table existed
		foreach ($res['answers'] as $a) $items[] = ['item_key' => $a['id'] ?? '', 'answer' => $a['answer'] ?? null, 'points' => null, 'weight' => 1,
			'applicable' => !empty($a['applicable']), 'evidence' => ($a['evidence'][0] ?? null), 'evidence_t' => null];
	}
	$order = ['greeting', 'need', 'understanding', 'resolution', 'closing'];
	usort($items, function ($a, $b) use ($order, $word_names) { $wa = strpos((string)$a['item_key'], 'word:') === 0; $wb = strpos((string)$b['item_key'], 'word:') === 0; if ($wa || $wb) return ($wa <=> $wb) ?: strcasecmp(pci_item_label($a['item_key'], $word_names), pci_item_label($b['item_key'], $word_names)); $x = array_search($a['item_key'], $order); $y = array_search($b['item_key'], $order); return ($x === false ? 99 : $x) <=> ($y === false ? 99 : $y); });
	$truthy = function ($v) { return $v === true || $v === 't' || $v === '1' || $v === 1; };
	$ans_text = function ($it) {
		if (strpos((string)($it['item_key'] ?? ''), 'word:') === 0) return ((float)($it['answer'] ?? 0)) >= 1 ? 'Used' : 'Not used';
		if ($it['answer'] === null || $it['answer'] === '') return 'n/a';
		$a = (float)$it['answer'];
		if ($a == 0) return 'No';
		if ($a == 1 && $it['points'] !== null && (float)$it['points'] >= 100) return 'Yes';
		return svg_n($a, 0) . ' / 5';
	};
	$wsum = 0.0;
	foreach ($items as $it) { if ($truthy($it['applicable']) && $it['points'] !== null) $wsum += (float)$it['weight']; }

	// ---- words -> turns: consecutive words with the same ROLE (agent/customer/ivr) form one turn, however many diarization labels the role has;
	// unmapped labels stay 'Speaker N'. Split on a pause over 3 s or about 450 characters.
	$wroles = [];
	foreach ($words as $w) { $r = $smap[(string)($w['spk'] ?? 0)] ?? null; $wroles[] = in_array($r, ['agent', 'customer', 'ivr'], true) ? $r : null; }
	// per-word roles (r) are stored by the worker: stereo channel of the word + the call's own agent channel (the diarizer can merge
	// two speakers in one label and the channel order varies per call). Old transcripts without r use the speaker-map logic below.
	$has_r = !$is_internal && count($words) > 0;
	foreach ($words as $w) { if (!in_array($w['r'] ?? null, ['agent', 'customer', 'ivr'], true)) { $has_r = false; break; } }
	if ($has_r) { $wroles = array_map(function ($w) { return $w['r']; }, $words); }
	// internal call, or every mapped label has the same role (diarizer merged the channels): role = louder stereo channel in the word's span
	$mroles = array_unique(array_filter(array_values($smap)));
	$en = $jd($tone['data'] ?? '')['energy'] ?? [];
	$ech = (is_array($en) && isset($en['ch']) && is_array($en['ch'])) ? $en['ch'] : [];
	// the call's own agent channel (set by AI Analysis or by hand); the settings value only when the call has none and it is a manual 0 / 1
	$ach = isset($tr['agent_channel']) && in_array((int)$tr['agent_channel'], [0, 1], true) ? (int)$tr['agent_channel'] : (((int)($ci_settings['agent_channel'] ?? -1)) === 1 ? 1 : 0); $och = 1 - $ach;
	$by_chan = false;
	if (!$has_r && $words && ($is_internal || count($mroles) === 1) && !empty($ech[$ach]) && !empty($ech[$och])) {
		$by_chan = true; $estep = (float)($en['step'] ?? 0.1); if ($estep <= 0) $estep = 0.1;
		$prev = 'agent';
		foreach ($words as $wi => $w) {
			$ws = (float)($w['s'] ?? 0); $we = max($ws, (float)($w['e'] ?? $ws));
			$i0 = max(0, (int)floor($ws / $estep)); $i1 = max($i0, (int)ceil($we / $estep) - 1);
			$ea = 0; $eo = 0;
			for ($i = $i0; $i <= $i1; $i++) {
				if (isset($ech[$ach][$i]) && $ech[$ach][$i] > -60) $ea += pow(10, $ech[$ach][$i] / 10);
				if (isset($ech[$och][$i]) && $ech[$och][$i] > -60) $eo += pow(10, $ech[$och][$i] / 10);
			}
			if ($ea > $eo) $prev = 'agent'; elseif ($eo > $ea) $prev = 'customer';
			$wroles[$wi] = $prev;
		}
	}
	if ($has_r) $ivr_flag = array_map(function ($r) { return $r === 'ivr'; }, $wroles);
	else $ivr_flag = ($by_chan && $is_internal) ? array_fill(0, count($words), false) : pci_ivr_flags($words, $wroles);   // IVR prompts before the first agent word, whatever the speaker cluster
	$turns = [];
	foreach ($words as $wi => $w) {
		$spk = $w['spk'] ?? 0; $ws = (float)($w['s'] ?? 0); $we = (float)($w['e'] ?? $ws);
		$key = $ivr_flag[$wi] ? 'ivr' : ($wroles[$wi] ?? ('spk' . $spk));
		if ($spk_rows) { $rk = $ivr_flag[$wi] ? 'ivr' : ($wroles[$wi] ?? 'other'); $key = 'spk' . $spk . '|' . $rk; }   // separate voices, keep per-word side/IVR
		$n = count($turns) - 1;
		if ($n < 0 || $turns[$n]['key'] !== $key || $ws - $turns[$n]['e'] > 3.0 || $turns[$n]['len'] > 450) {
			$turns[] = ['key' => $key, 'spk' => $spk, 's' => $ws, 'e' => $we, 'len' => 0, 'w' => []]; $n++;
		}
		$turns[$n]['w'][] = ['i' => $wi, 's' => $ws, 't' => (string)($w['w'] ?? '')];
		$turns[$n]['e'] = max($turns[$n]['e'], $we); $turns[$n]['len'] += strlen((string)($w['w'] ?? '')) + 1;
	}
	$who = function ($key, $spk) use ($agent_disp, $agent_name, $cust_name, $is_internal, $has_r, $call, $al_plain, $al_use, &$agent_ext_suffix, $spk_rows) {
		$role_key = $key;
		if (strpos($key, '|') !== false) { $parts = explode('|', $key, 2); $role_key = $parts[1]; }
		if ($spk_rows && isset($spk_rows[(string)$spk])) {
			$sr = $spk_rows[(string)$spk]; $rs = in_array($sr['side'] ?? '', ['agent', 'customer', 'ivr'], true) ? $sr['side'] : 'other';
			$sd = in_array($role_key, ['agent', 'customer', 'ivr'], true) ? $role_key : $rs;
			$dn = trim((string)($sr['display_name'] ?? ''));
			if ($dn !== '') return [$dn, $sd];
			return [$sd === 'ivr' ? 'IVR' : 'Speaker ' . ((int)$spk + 1), $sd];
		}
		$key = $role_key;
		if ($key === 'agent' && $al_plain) return [$agent_disp, 'agent'];
		if ($key === 'agent') return [($is_internal || ($has_r && trim((string)$agent_name) !== '')) ? $agent_disp . $agent_ext_suffix : $agent_disp, 'agent'];
		if ($key === 'customer') return [$is_internal ? 'Other party (staff)' : $cust_name, 'customer'];
		if ($key === 'ivr') return ['IVR', 'ivr'];
		return ['Speaker ' . ((int)$spk + 1), 'other'];
	};

	// ---- locate each quote in the word list: tokens must follow each other; the match nearest to the stated start time wins
	$norm = function ($s) { return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', (string)$s)); };
	$wn = []; foreach ($words as $w) $wn[] = $norm($w['w'] ?? '');
	$locate = function ($quote, $t) use ($wn, $words, $norm) {
		$qt = [];
		foreach (preg_split('/\s+/u', trim((string)$quote)) as $x) { $x = $norm($x); if ($x !== '') $qt[] = $x; }
		$n = count($qt); $cnt = count($wn);
		if ($n === 0 || $cnt === 0) return null;
		$best = null; $bf = false; $bd = INF; $bm = 0;
		for ($i = 0; $i < $cnt; $i++) {
			if ($wn[$i] !== $qt[0]) continue;
			$m = 1; while ($m < $n && $i + $m < $cnt && $wn[$i + $m] === $qt[$m]) $m++;
			$full = ($m === $n);
			if (!$full && $m < min($n, 3)) continue;
			$d = $t === null ? -$m : abs((float)($words[$i]['s'] ?? 0) - (float)$t);
			if ($best === null || ($full && !$bf) || ($full === $bf && $d < $bd)) { $best = [$i, min($cnt - 1, $i + ($full ? $m : $n) - 1)]; $bf = $full; $bd = $d; }
		}
		if ($best !== null) return $best;
		if ($t === null) return null;
		for ($i = 0; $i < $cnt; $i++) { if ((float)($words[$i]['s'] ?? 0) >= (float)$t - 0.3) return [$i, min($cnt - 1, $i + $n - 1)]; }
		return null;
	};
	$kinds = ['issues' => ['issue', 'Issue', 'ci-chip-issue', 'Issues'], 'action_items' => ['action', 'Action item', 'ci-chip-action', 'Action items'], 'outcomes' => ['outcome', 'Outcome', 'ci-chip-outcome', 'Outcomes']];
	$insight_lists = [];
	$hl = [];
	foreach ($kinds as $col => $kd) {
		$lst = [];
		foreach ($jd($ins[$col] ?? '') as $x) {
			if (!is_array($x) || trim((string)($x['text'] ?? '')) === '') continue;
			$t = (isset($x['t']) && is_numeric($x['t'])) ? (float)$x['t'] : null;
			$lst[] = ['text' => (string)$x['text'], 'quote' => (string)($x['quote'] ?? ''), 't' => $t];
			if (trim((string)($x['quote'] ?? '')) !== '') {
				$rg = $locate($x['quote'], $t);
				if ($rg) for ($k = $rg[0]; $k <= $rg[1]; $k++) $hl[$k] = [$kd[0], $kd[1] . ': ' . $x['text']];
			}
		}
		$insight_lists[$col] = $lst;
	}
	$ints = $jd($tone['interruptions'] ?? '');
	$sw = ['a' => [], 'c' => []];
	foreach ($sent as $r) { if (isset($sw[$r['speaker']])) $sw[$r['speaker']][] = [(float)$r['t_start'], (float)$r['t_end'], $r['label'], (float)$r['score']]; }
	$sent_at = function ($role, $t) use ($sw) {
		$k = $role === 'agent' ? 'a' : ($role === 'customer' ? 'c' : ''); if ($k === '') return '';
		$hit = '';
		foreach ($sw[$k] as $w) { if ($w[0] <= $t) $hit = $w; else break; }
		return ($hit !== '' && $t <= $hit[1] + 15) ? $hit[2] : '';
	};
	$cat_hits = [];
	foreach ($cats as $c) foreach ($jd($c['matches']) as $m) { if (isset($m['t'])) $cat_hits[] = [(float)$m['t'], $c['name']]; }

	$nz = function ($v, $suffix = '', $d = 1) { return ($v === null || $v === '') ? 'n/a' : svg_n($v, $d) . $suffix; };
	$grade = $score ? ($score['grade'] ?: svg_grade_for($score['total_score'])) : '';
	$agent_label = trim((string)$agent_name) !== '' ? $agent_name . $ext_suffix : ($ext !== '' ? $ext : 'Agent');
	if ($al_plain) $agent_label = $al_name;
	elseif ($al_use && $al_src === 'extension' && trim((string)$agent_name) === '') $agent_label = $al_name . $ext_suffix;
	elseif ($al_use && $al_src === 'spoken_known' && $al_name !== '') $agent_label = $al_name;
	// AI-identified agent person (worker/agent_person.py, per-domain setting, off by default): shown when confident enough
	$ap_name = trim((string)($tr['agent_person'] ?? '')); $ap_src = (string)($tr['agent_person_source'] ?? '');
	$ap_conf = ($tr['agent_person_confidence'] ?? '') !== '' && !empty($tr) ? (float)$tr['agent_person_confidence'] : null;
	$ap_on = ($ci_settings['agent_person_ai'] ?? false) === true || ($ci_settings['agent_person_ai'] ?? '') === 't';
	if (!$is_internal && $ap_name !== '' && strpos($ap_src, 'ai_unknown') !== 0 && $ap_src !== 'ai_error' && $ap_conf !== null && $ap_conf >= 0.7) {
		$ap_sfx_ext = trim((string)($tr['agent_person_extension'] ?? ''));   // the person's own extension only, never the call's
		$agent_ext_suffix = $ap_sfx_ext !== '' ? ' (' . $ap_sfx_ext . ')' : '';
		$agent_label = $ap_name . $agent_ext_suffix;
		$agent_disp = $ap_name;
	}
	$ap_row = '';
	if (!$is_internal && ($ap_on || $ap_name !== '')) {
		$ap_ev = json_decode((string)($tr['agent_person_evidence'] ?? ''), true);
		$ap_title = is_array($ap_ev) ? implode(' | ', array_map('strval', $ap_ev)) : (string)($tr['agent_person_evidence'] ?? '');
		$ap_txt = ($ap_name !== '' ? $ap_name : 'unknown') . ($ap_src === 'manual' ? ' (assigned)' : ($ap_src === 'voice_match' ? ' (voice profile ' . round($ap_conf * 100) . '%)' : ($ap_conf !== null ? ' (AI ' . round($ap_conf * 100) . '%)' : '')));
		$ap_ext = trim((string)($tr['agent_person_extension'] ?? ''));
		if ($ap_name !== '' && $ap_ext !== '') $ap_txt .= ' - own extension ' . $ap_ext;
		$ap_row = pci_kv('Identified agent', '<span title="' . pci_h($ap_title) . '">' . pci_h($ap_txt) . '</span>');
	}
	// sentiment on the -5..+5 scale: quarter table first, scorer averages (-1..+1) x5 as fallback
	$agent_sent = $sq['agent_overall'] ?? null; $cust_sent = $sq['customer_overall'] ?? null;
	if (($agent_sent === null || $agent_sent === '') && ($score['sentiment_agent_avg'] ?? '') !== '') $agent_sent = 5 * (float)$score['sentiment_agent_avg'];
	if (($cust_sent === null || $cust_sent === '') && ($score['sentiment_cust_avg'] ?? '') !== '') $cust_sent = 5 * (float)$score['sentiment_cust_avg'];
	$reviewed_now = $score && !empty($score['reviewed_at']);
	$removed_now = !empty($call['review_removed_at']);
	$reviewed_by = trim((string)($score['reviewed_by'] ?? '')); if ($reviewed_by === '') $reviewed_by = 'unknown';
	$removed_by = trim((string)($call['review_removed_by'] ?? '')); if ($removed_by === '') $removed_by = 'unknown';
	$agent_reviewed = !empty($call['agent_review_at']);
	$agent_review_by = trim((string)($call['agent_review_by'] ?? '')); if ($agent_review_by === '') $agent_review_by = 'unknown';
	$review_txt = $removed_now
		? '<span class="ci-muted" title="' . pci_h($call['review_removed_at']) . '">Removed from review by ' . pci_h($removed_by) . ' on ' . pci_h(substr((string)$call['review_removed_at'], 0, 10)) . '</span>'
		: ($agent_reviewed
			? pci_tag('Needs agent review', 'ci-tag-alert', 'Flagged by ' . $agent_review_by . ' on ' . substr((string)$call['agent_review_at'], 0, 16)) . ' <span class="ci-muted">flagged by ' . pci_h($agent_review_by) . ' on ' . pci_h(substr((string)$call['agent_review_at'], 0, 10)) . '</span>'
				. ($reviewed_now ? '<br><span>Reviewed by ' . pci_h($reviewed_by) . ' on ' . pci_h(substr((string)$score['reviewed_at'], 0, 10)) . '</span>' : '')
			: ($reviewed_now
				? '<span title="' . pci_h($score['reviewed_at']) . '">Reviewed by ' . pci_h($reviewed_by) . ' on ' . pci_h(substr((string)$score['reviewed_at'], 0, 10)) . '</span>'
				: '<span class="ci-muted">' . ($score ? 'Not reviewed' : 'No score yet') . '</span>'));

	$document['title'] = 'Call Details';
	require_once "resources/header.php";

	$sub = '<span><b>' . pci_h($agent_label) . '</b></span><span>' . pci_h(substr((string)$call['start_stamp'], 0, 16)) . '</span><span>' . pci_h(pci_fmt_time($call['duration_s'])) . '</span>'
		. ($grade !== '' ? '<span>' . pci_grade_badge($grade) . '</span>' : '') . ($is_internal ? '<span>' . pci_tag('Internal') . '</span>' : '')
		. ($call['status'] !== 'done' ? '<span>' . pci_tag((string)$call['status']) . '</span>' : '') . '<span><a href="calls.php">&laquo; All calls</a></span>';
	echo pci_page_open('calls.php', 'Call Details', $sub);

	// ---- card 1: metadata
	$vc = $database->select("select similarity, matched from v_pbx_ci_voice_checks where call_uuid = :c", ['c' => $call['uuid']], 'row');
	$voice_txt = !empty($vc) ? (($vc['matched'] === true || $vc['matched'] === 't') ? 'yes' : 'no') . ' (' . number_format((float)$vc['similarity'], 2) . ')' : 'not checked / feature off';
	$caller_name = trim((string)($cdr['caller_id_name'] ?? ''));
	$caller_num = trim((string)($cdr['caller_id_number'] ?? ''));
	$dialed_num = trim((string)($cdr['caller_destination'] ?? ''));
	$dest_num = trim((string)($cdr['destination_number'] ?? ''));
	if ($dialed_num === '') $dialed_num = $dest_num;
	$external_meta = '';
	if (!$is_internal) {
		$external_meta .= pci_kv('Caller ID', pci_h($caller_name !== '' ? $caller_name : 'n/a'))
			. pci_kv('Phone #', pci_h($caller_num !== '' ? $caller_num : 'n/a'))
			. pci_kv('Dialed #', pci_h($dialed_num !== '' ? $dialed_num : 'n/a'));
		if ($dest_num !== '' && $dest_num !== $dialed_num && $dest_num !== $caller_num) $external_meta .= pci_kv('Destination', pci_h($dest_num));
	}
	$meta = '<div class="ci-kv">'
		. pci_kv('Timestamp', pci_h(substr((string)$call['start_stamp'], 0, 19)))
		. pci_kv('Agent', pci_h($agent_label))
		. $ap_row
		. pci_kv('Direction', pci_h($is_internal ? 'Internal' : ucfirst((string)$call['direction'])))
		. $external_meta
		. pci_kv('Review', $review_txt)
		. pci_kv('Duration', pci_h(pci_fmt_time($call['duration_s'])))
		. pci_kv('Transcription model', pci_h($tr['model'] ?? 'n/a'))
		. pci_kv('Scoring model', pci_h($score['model'] ?? ($ins['model'] ?? 'n/a')))
		. pci_kv('Voice match', pci_h($voice_txt))
		. pci_kv('Agent sentiment', ci_sent_html($agent_sent, null, true))
		. pci_kv('Customer sentiment', ci_sent_html($cust_sent, $sq['trend'] ?? null, true))
		. '</div>';
	$mark_form = '';
	if (permission_exists('pbx_call_intel_review')) {
		$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
		$mbuttons = '';
		if ($call['status'] !== 'skipped') {
			$mbuttons .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-markform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
				. '<input type="hidden" name="mark" value="' . ($is_internal ? 'external' : 'internal') . '"><input type="submit" class="ci-btn ci-btn-sm" value="' . ($is_internal ? 'Mark as external' : 'Mark as internal') . '"></form>';
		}
		if ($score && !$is_internal && $call['status'] === 'done' && !$reviewed_now && !$removed_now) {
			$mbuttons .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-markform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
				. '<input type="hidden" name="mark" value="reviewed"><input type="submit" class="ci-btn ci-btn-sm ci-btn-primary" value="Mark reviewed"></form>';
		}
		if ($score && !$is_internal && $call['status'] === 'done' && !$removed_now) {
			if ($agent_reviewed) {
				$mbuttons .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-markform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
					. '<input type="hidden" name="mark" value="clear_agent_review"><input type="submit" class="ci-btn ci-btn-sm" value="Clear agent review"></form>';
			} elseif (!$reviewed_now) {
				$mbuttons .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-markform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
					. '<input type="hidden" name="mark" value="needs_agent_review"><input type="submit" class="ci-btn ci-btn-sm" value="Needs Agent Review"></form>';
			}
		}
		if ($score && !$is_internal) $mbuttons .= '<a class="ci-btn ci-btn-sm" href="email_review.php?id=' . pci_h(urlencode($id)) . '">Email review</a>';
		if ($mbuttons !== '') $mark_form = '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">' . $mbuttons . '</div>';
	}
	if (permission_exists('pbx_call_intel_review') && isset($token) && !$is_internal) {
		$exts = $database->select("select extension, effective_caller_id_name, description from v_extensions where domain_uuid = :d order by extension", ['d' => $domain_uuid], 'all');
		if (is_array($exts) && $exts) {
			$meta .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-agentform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
				. '<input type="hidden" name="mark" value="change_agent"><label for="ci-agent-ext" class="ci-muted ci-small">Change agent</label><select class="ci-select" id="ci-agent-ext" name="agent_extension">';
			foreach ($exts as $x) {
				$nm = trim((string)$x['effective_caller_id_name']); if ($nm === '') $nm = trim((string)$x['description']);
				$meta .= '<option value="' . pci_h($x['extension']) . '"' . ((string)$x['extension'] === (string)$call['agent_extension'] ? ' selected' : '') . '>' . pci_h(($nm !== '' ? $nm . ' — ' : '') . $x['extension']) . '</option>';
			}
			$meta .= '</select><input type="submit" class="ci-btn ci-btn-sm" value="Change agent" onclick="return confirm(\'Change the agent on this call? Reports and scores will show the new agent; score values are not changed.\');"></form>';
		}
	}
	if (permission_exists('pbx_call_intel_review') && isset($token) && !$is_internal && !empty($tr)) {
		$ppl = $database->select("select uuid, name from v_pbx_ci_people where domain_uuid = :d and merged_into is null order by lower(name), name", ['d' => $domain_uuid], 'all');
		$cur_ap = strtolower(trim((string)($tr['agent_person'] ?? '')));
		$meta .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-agentform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
			. '<input type="hidden" name="mark" value="assign_agent"><label for="ci-agent-person" class="ci-muted ci-small">Assign AI agent</label><select class="ci-select" id="ci-agent-person" name="person_uuid"><option value="">Unassigned (unknown)</option>';
		foreach (is_array($ppl) ? $ppl : [] as $pp) {
			$pn = trim((string)$pp['name']);
			$meta .= '<option value="' . pci_h($pp['uuid']) . '"' . ($cur_ap !== '' && strtolower($pn) === $cur_ap ? ' selected' : '') . '>' . pci_h($pn) . '</option>';
		}
		$meta .= '</select><input type="submit" class="ci-btn ci-btn-sm" value="Assign agent" onclick="return confirm(\'Assign this call to the selected person? This changes AI attribution only and does not change FusionPBX extensions.\');"></form>';
	}
	$c1 = pci_card('Call Metadata', $meta, 'ci-c4', $mark_form);
	// ---- notes (visible to everyone who can view; adding needs the review permission)
	$nb = '';
	if ($notes) {
		$nb .= '<ul class="ci-notes">';
		foreach ($notes as $n) $nb .= '<li class="ci-note"><div class="ci-note-h"><b>' . pci_h($n['author'] !== null && $n['author'] !== '' ? $n['author'] : 'unknown') . '</b> &middot; ' . pci_h(substr((string)$n['insert_date'], 0, 16)) . '</div><div class="ci-note-t">' . pci_h($n['note']) . '</div></li>';
		$nb .= '</ul>';
	} else { $nb .= '<p class="ci-muted">No notes on this call.</p>'; }
	if (permission_exists('pbx_call_intel_review') && isset($token)) {
		$nb .= '<form method="post" action="call.php?id=' . pci_h(urlencode($id)) . '" class="ci-noteform"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
			. '<input type="hidden" name="mark" value="add_note"><textarea name="note" maxlength="4000" required aria-label="Add a note" placeholder="Add a note about this call"></textarea>'
			. '<div style="margin-top:8px"><input type="submit" class="ci-btn ci-btn-sm ci-btn-primary" value="Add note"></div></form>';
	}
	echo '<div class="ci-grid">' . pci_card('Notes', $nb, 'ci-c12') . '</div>';

	// ---- card 2: scorecard
	if ($is_internal && !$score) {
		$b = '<p class="ci-muted">Internal call (staff to staff): not scored and not counted in reports.</p>';
	} elseif ($score && $score['total_score'] === null) {
		$b = '<p class="ci-muted">Not scorable: every questionnaire item was N/A for this call.</p>';
	} elseif ($score) {
		$b = '<div class="ci-score-top">' . pci_grade_badge($grade, 'ci-grade-xl') . '<div><div class="ci-score-n">' . pci_h(svg_n($score['total_score'], 1)) . '</div><div class="ci-muted">out of 100</div></div></div><ul class="ci-items">';
		foreach ($items as $it) {
			$app = $truthy($it['applicable']) && $it['points'] !== null;
			$key = (string)$it['item_key']; $lost = ($app && $wsum > 0) ? (100.0 - (float)$it['points']) * (float)$it['weight'] / $wsum : 0.0;
			$b .= '<li class="ci-item"><div class="ci-item-h"><b title="' . pci_h(strpos($key, 'word:') === 0 ? 'Word usage rule' : ($qdef[$key] ?? '')) . '">' . pci_h(pci_item_label($key, $word_names)) . '</b><span class="ci-item-m">'
				. ($app ? pci_h($ans_text($it)) . ' &middot; ' : 'N/A &middot; ') . 'weight ' . pci_h(svg_n($it['weight'], 1)) . '</span></div>';
			if ($app) {
				$b .= '<div class="ci-bar" title="' . pci_h(svg_n($it['points'], 0)) . ' of 100"><i style="width:' . svg_n(max(0, min(100, (float)$it['points']))) . '%;background:' . pci_h(svg_pct_color($it['points'])) . '"></i></div>'
					. '<div class="ci-item-m">' . ($lost > 0.05 ? 'Points lost: <b>&minus;' . pci_h(svg_n($lost, 1)) . '</b>' : 'No points lost') . '</div>';
			}
			if (!empty($it['evidence'])) {
				$et = $it['evidence_t'];
				$b .= '<div class="ci-quote">' . (($et !== null && $et !== '') ? '<a href="#" data-seek="' . pci_h(svg_n($et, 1)) . '" title="Play from here">' . pci_h(pci_fmt_time($et)) . '</a>' : '') . '&ldquo;' . pci_h($it['evidence']) . '&rdquo;</div>';
			}
			$b .= '</li>';
		}
		$b .= '</ul>' . (!$items ? '<p class="ci-muted">No item detail.</p>' : '') . '<p class="ci-muted ci-small ci-gradenote">' . pci_h(PCI_GRADE_NOTE) . '</p>';
	} else { $b = '<p class="ci-muted">Not scored yet.</p>'; }
	if ($score && $score['total_score'] === null) $b .= '<p class="ci-muted ci-small ci-gradenote">' . pci_h(PCI_GRADE_NOTE) . '</p>';
	$c2 = pci_card('Scorecard', $b, 'ci-c4');

	// ---- card 3: sentiment + speaker time
	$ac = ci_role_color('agent'); $cc = ci_role_color('customer');
	$sp = $sq ? [[$sq['agent_q1'], $sq['agent_q2'], $sq['agent_q3'], $sq['agent_q4']], [$sq['customer_q1'], $sq['customer_q2'], $sq['customer_q3'], $sq['customer_q4']]] : null;
	$b = '';
	if ($sp && count(array_filter(array_merge($sp[0], $sp[1]), function ($v) { return $v !== null && $v !== ''; })) > 0) {
		$cv = function ($a) { return array_map(function ($v) { return ($v === null || $v === '') ? null : (float)$v; }, $a); };
		$b .= svg_legend([['Agent', $ac, 'line'], ['Customer', $cc, 'line']])
			. svg_lines([['name' => 'Agent', 'color' => $ac, 'points' => $cv($sp[0])], ['name' => 'Customer', 'color' => $cc, 'points' => $cv($sp[1])]],
				['x' => ['Q1', 'Q2', 'Q3', 'Q4'], 'w' => 380, 'h' => 250, 'ymin' => -5, 'ymax' => 5, 'ystep' => 1, 'xtitle' => 'Call quarter', 'ytitle' => 'Sentiment', 'dec' => 2, 'label' => 'sentiment per call quarter']);
	} else { $b .= '<p class="ci-muted">No sentiment data for this call.</p>'; }
	$b .= '<h3 class="ci-sec">Speaker Time</h3>';
	$ta = $tone['talk_agent_s'] ?? null; $tc = $tone['talk_customer_s'] ?? null; $nt = $tone['nontalk_s'] ?? null;
	if ($ta !== null && $ta !== '' && $tc !== null && $tc !== '') {
		$b .= svg_legend([['Agent', $ac], ['Customer', $cc], ['Non-talk', '#cfeef3']])
			. svg_stack([['label' => '', 'segs' => [
				['value' => $ta, 'color' => $ac, 'name' => 'Agent', 'unit' => svg_n($ta, 0) . ' s', 'tc' => '#fff'],
				['value' => $tc, 'color' => $cc, 'name' => 'Customer', 'unit' => svg_n($tc, 0) . ' s', 'tc' => '#16191f'],
				['value' => $nt, 'color' => '#cfeef3', 'name' => 'Non-talk', 'unit' => svg_n($nt, 0) . ' s', 'tc' => '#16191f']]]],
				['w' => 380, 'label_w' => 0, 'row_h' => 34, 'label' => 'speaker time']);
	} else { $b .= '<p class="ci-muted">Not available for this recording.</p>'; }
	$c3 = pci_card('Sentiment', $b, 'ci-c4');
	echo '<div class="ci-grid">' . $c1 . $c2 . $c3 . '</div>';

	// ---- full width: loudness
	$ld = $jd($tone['loudness_db'] ?? '');
	if (!empty($ld['agent']) || !empty($ld['customer'])) {
		$b = svg_legend([['Agent', $ac], ['Customer', $cc], ['Non-talk', '#cfeef3'], ['Interruption', '#f2c230']])
			. '<div class="ci-chart-scroll">' . svg_loudness([['name' => 'Agent', 'color' => $ac, 'db' => $ld['agent'] ?? []], ['name' => 'Customer', 'color' => $cc, 'db' => $ld['customer'] ?? []]],
				$call['duration_s'], ['w' => 1100, 'step' => $ld['step'] ?? 1, 'ints' => $ints, 'label' => 'loudness per speaker over time']) . '</div>'
			. '<p class="ci-muted ci-small">Click the chart to play from that moment. '
			. 'Non-talk ' . pci_h($nz($tone['nontalk_pct'] ?? null, '%')) . ' of the call (' . pci_h($nz($tone['nontalk_s'] ?? null, ' s', 0)) . '), '
			. pci_h((string)($tone['interruptions_count'] ?? 0)) . ' interruption(s)' . (($tone['interruptions_s'] ?? '') !== '' ? ' totalling ' . pci_h(svg_n($tone['interruptions_s'], 1)) . ' s' : '') . '.</p>';
	} else { $b = '<p class="ci-muted">Loudness is not available for this recording (needs a stereo recording).</p>'; }
	echo '<div class="ci-grid">' . pci_card('Loudness', $b, 'ci-c12') . '</div>';

	// ---- summary / analytics / categories
	$b = '';
	if ($ins) {
		$r = (string)($ins['resolved'] ?? '');
		$b .= '<p class="ci-summary">' . pci_h($ins['summary'] ?? '') . '</p><div class="ci-kv">' . pci_kv('Topic', pci_h($ins['topic'] ?? 'n/a'))
			. pci_kv('Resolved', in_array($r, ['yes', 'no', 'unclear'], true) ? '<span class="ci-res ci-res-' . pci_h($r) . '">' . pci_h(ucfirst($r)) . '</span>' : 'n/a') . '</div>';
	} else { $b = '<p class="ci-muted">No AI summary for this call.</p>'; }
	$c4 = pci_card('Summary', $b, 'ci-c4');

	$b = '';
	foreach ($kinds as $col => $kd) {
		$b .= '<h3>' . pci_h($kd[3]) . '</h3>';
		if (!$insight_lists[$col]) { $b .= '<p class="ci-muted ci-small">None found.</p>'; continue; }
		$b .= '<div class="ci-chips">';
		foreach ($insight_lists[$col] as $x) {
			$b .= '<a href="#" class="ci-chip ' . $kd[2] . '"' . ($x['t'] !== null ? ' data-seek="' . pci_h(svg_n($x['t'], 1)) . '"' : '') . ' title="' . pci_h($x['quote'] !== '' ? "\u{201C}" . $x['quote'] . "\u{201D}" : $x['text']) . '">'
				. pci_h($x['text']) . ($x['t'] !== null ? '<small>' . pci_h(pci_fmt_time($x['t'])) . '</small>' : '') . '</a>';
		}
		$b .= '</div>';
	}
	$c5 = pci_card('Call Analytics', $b, 'ci-c4');

	$b = '';
	foreach ($cats as $c) {
		$ts = []; foreach ($jd($c['matches']) as $m) { if (isset($m['t'])) $ts[] = (float)$m['t']; }
		sort($ts); $shown = array_slice($ts, 0, 10); $alert = ($c['alert'] === true || $c['alert'] === 't');
		$b .= '<div class="ci-cat-row">' . pci_tag($c['name'] . ' (' . (int)$c['match_count'] . ')', 'ci-tag-cat' . ($alert ? ' ci-tag-alert' : ''), $alert ? 'Alert category' : '') . '<div class="ci-cat-times">';
		foreach ($shown as $t) $b .= '<a href="#" data-seek="' . pci_h(svg_n($t, 1)) . '">' . pci_h(pci_fmt_time($t)) . '</a>';
		if (count($ts) > count($shown)) $b .= '<span class="ci-muted ci-small">+' . (count($ts) - count($shown)) . ' more</span>';
		$b .= '</div></div>';
	}
	if (!$cats) $b = '<p class="ci-muted">No categories matched.</p>';
	$c6 = pci_card('Categories', $b, 'ci-c4');
	echo '<div class="ci-grid">' . $c4 . $c5 . $c6 . '</div>';

	// ---- people on this call: diarized speakers; a name only when it is stated in the call
	if ($spk_rows) {
		$named = 0; $b = '';
		foreach ($spk_rows as $sk => $sr) {
			$dn = trim((string)($sr['display_name'] ?? '')); if ($dn !== '') $named++;
			$src = $sr['name_source'] ?? '';
			$side = in_array($sr['side'] ?? '', ['agent', 'customer', 'ivr'], true) ? $sr['side'] : '';
			$tag = $dn !== '' ? pci_tag($src === 'self_intro' ? 'Self-introduced' : 'Named on call', 'ci-tag-cat') : ($side === 'ivr' ? pci_tag('Automated', 'ci-tag-ivr') : pci_tag('Unnamed voice', 'ci-tag-int'));
			$label = $dn !== '' ? $dn : ($side === 'ivr' ? 'IVR / automated' : 'Speaker ' . ((int)$sk + 1));
			$meta = ($side !== '' ? pci_h($side) . ' &middot; ' : '') . pci_h((string)(int)$sr['word_count']) . ' words &middot; ' . pci_h(svg_n((float)$sr['seconds'], 0)) . ' s';
			$ev = '';
			if ($dn !== '' && trim((string)($sr['evidence'] ?? '')) !== '') {
				$et = ($sr['evidence_ts'] ?? '') !== '' && $sr['evidence_ts'] !== null ? (float)$sr['evidence_ts'] : null;
				$ev = '<div class="ci-person-ev">' . pci_h("\u{201C}" . $sr['evidence'] . "\u{201D}")
					. ($et !== null ? ' <a href="#" data-seek="' . pci_h(svg_n($et, 1)) . '">' . pci_h(pci_fmt_time($et)) . '</a>' : '') . '</div>';
			}
			$b .= '<div class="ci-person"><div class="ci-person-name"><b>' . pci_h($label) . '</b> ' . $tag . '</div>'
				. '<div class="ci-person-meta ci-muted">' . $meta . '</div>' . $ev . '</div>';
		}
		$note = $named === 0 ? '<p class="ci-muted ci-small">No names are stated in this call; the separate voices are listed as they were detected.</p>' : '';
		$b .= $note . '<p class="ci-muted ci-small">Names come only from what is said in the call. Unnamed voices are kept separate.</p>';
		echo '<div class="ci-grid">' . pci_card('People on this call', $b, 'ci-c12') . '</div>';
	}

	// ---- transcript
	ob_start();
	if (!$turns) { echo '<div class="ci-card-b"><p class="ci-muted">No transcript yet.</p></div>'; }
	else { ?>
<div class="ci-tx" id="transcript">
<?php foreach ($turns as $ti => $t) {
	[$wname, $role] = $who($t['key'], $t['spk']);
	$color = ci_role_color($role, (int)$t['spk']);
	$tags = '';
	if ($role === 'ivr') $tags .= pci_tag('IVR', 'ci-tag-ivr');
	foreach ($ints as $it) { if (($it['by'] ?? '') === $role && (float)$it['t'] >= $t['s'] - 0.6 && (float)$it['t'] <= $t['e'] + 0.6) { $tags .= pci_tag('Interruption', 'ci-tag-int', 'Interrupted at ' . pci_fmt_time($it['t']) . ' (' . svg_n($it['s'] ?? 0, 1) . ' s overlap)'); break; } }
	$seen = [];
	foreach ($cat_hits as $ch) { if ($ch[0] >= $t['s'] - 0.3 && $ch[0] <= $t['e'] + 0.3 && !isset($seen[$ch[1]])) { $seen[$ch[1]] = 1; $tags .= pci_tag($ch[1], 'ci-tag-cat'); } }
	$lab = $sent_at($role, $t['s']); ?>
<div class="ci-turn" data-s="<?php echo pci_h(svg_n($t['s'], 2)); ?>" data-e="<?php echo pci_h(svg_n($t['e'], 2)); ?>" style="--c:<?php echo pci_h(svg_color($color)); ?>">
	<div class="ci-ico-c"><?php echo $lab !== '' ? ci_sent_icon($lab, 18) : ''; ?></div>
	<div>
		<div class="ci-who"><a href="#" data-seek="<?php echo pci_h(svg_n($t['s'], 2)); ?>" title="Play from here"><b><?php echo pci_h($wname); ?></b> &ndash; <?php echo pci_h(pci_fmt_time($t['s'])); ?></a></div>
		<?php if ($tags !== '') echo '<div class="ci-tags">' . $tags . '</div>'; ?>
		<div class="ci-tx-t"><?php foreach ($t['w'] as $w) {
			$h = $hl[$w['i']] ?? null;
			echo '<span class="ci-w' . ($h ? ' ci-hl-' . $h[0] . '" title="' . pci_h($h[1]) : '') . '" data-s="' . pci_h(svg_n($w['s'], 2)) . '">' . pci_h($w['t']) . '</span> ';
		} ?></div>
	</div>
</div>
<?php } ?>
</div>
<?php }
	$tx = ob_get_clean();
	$head = '<div class="ci-sticky"><div class="ci-sticky-row"><h2>Transcript</h2><input type="search" class="ci-input" id="tx-search" placeholder="Search the transcript" aria-label="Search the transcript">'
		. '<span class="ci-count" id="tx-count"></span><label class="ci-toggle"><input type="checkbox" id="tx-auto" checked> Auto-scroll</label></div>'
		. ($can_play ? '<div class="ci-sticky-row"><audio id="player" class="ci-player" controls preload="metadata" src="audio.php?id=' . pci_h(urlencode($call['uuid'])) . '"></audio></div>'
			: '<div class="ci-sticky-row"><span class="ci-muted">Audio not available.</span></div>') . '</div>';
	echo '<div class="ci-grid"><section class="ci-card ci-c12 ci-flat">' . $head . $tx . '</section></div>';
	echo pci_page_close();
	echo pci_seek_js();
?>
<script>
(function () {
	var nav = document.querySelector('.navbar');   // keep the sticky player below a fixed FusionPBX menu
	if (nav && getComputedStyle(nav).position === 'fixed') document.querySelector('.ci-page').style.setProperty('--ci-top', nav.offsetHeight + 'px');
	var player = document.getElementById('player'), box = document.getElementById('transcript');
	if (!box) return;
	var turns = Array.prototype.slice.call(box.querySelectorAll('.ci-turn'));
	var tS = turns.map(function (t) { return parseFloat(t.dataset.s); });
	var tE = turns.map(function (t) { return parseFloat(t.dataset.e); });
	var auto = document.getElementById('tx-auto'), curT = -1, curW = null, mine = false;
	function findTurn(t) {
		for (var i = turns.length - 1; i >= 0; i--) { if (tS[i] <= t) return t <= tE[i] + 0.8 ? i : -1; }
		return -1;
	}
	function place(el) { box.scrollTop = Math.max(0, el.offsetTop - 12); }
	function update() {
		if (!player) return;
		var t = player.currentTime, i = findTurn(t);
		if (i !== curT) {
			if (curT >= 0) turns[curT].classList.remove('ci-curturn');
			if (curW) { curW.classList.remove('ci-cur'); curW = null; }
			curT = i;
			if (i >= 0) {
				turns[i].classList.add('ci-curturn');
				if (auto.checked) { var top = turns[i].offsetTop - 12; if (top < box.scrollTop || top > box.scrollTop + box.clientHeight - 120) place(turns[i]); }
			}
		}
		if (i >= 0) {                            // current word, active turn only
			var ws = turns[i].querySelectorAll('.ci-w'), w = null;
			for (var k = 0; k < ws.length; k++) { if (parseFloat(ws[k].dataset.s) <= t) w = ws[k]; else break; }
			if (w !== curW) { if (curW) curW.classList.remove('ci-cur'); if (w) w.classList.add('ci-cur'); curW = w; }
		}
	}
	if (player) { player.addEventListener('timeupdate', update); player.addEventListener('seeked', update); }
	window.ciShowAt = function (s) {             // scroll the transcript to a time (chips, scorecard quotes, charts)
		var i = findTurn(s); if (i < 0) { for (i = turns.length - 1; i > 0 && tS[i] > s; i--); }
		if (i < 0 || !turns[i]) return;
		place(turns[i]); turns[i].classList.remove('ci-flash'); void turns[i].offsetWidth; turns[i].classList.add('ci-flash');
	};
	['wheel', 'touchmove', 'mousedown'].forEach(function (ev) { box.addEventListener(ev, function () { auto.checked = false; }, { passive: true }); });
	box.addEventListener('click', function (e) {   // click a word to play from it
		var w = e.target.closest('.ci-w'); if (!w || !player) return;
		player.currentTime = parseFloat(w.dataset.s); player.play();
	});
	var s = document.getElementById('tx-search'), cnt = document.getElementById('tx-count'), hits = [], pos = -1;
	function run() {                             // mark matching turns, jump to the first
		var q = s.value.trim().toLowerCase(); hits = []; pos = -1;
		turns.forEach(function (el) {
			var m = q !== '' && el.textContent.toLowerCase().indexOf(q) >= 0;
			el.classList.toggle('ci-hit', m); if (m) hits.push(el);
		});
		cnt.textContent = q === '' ? '' : hits.length + ' turn' + (hits.length === 1 ? '' : 's');
		if (hits.length) { pos = 0; auto.checked = false; place(hits[0]); }
	}
	s.addEventListener('input', run);
	s.addEventListener('keydown', function (e) {  // Enter: next match
		if (e.key !== 'Enter' || !hits.length) return;
		pos = (pos + 1) % hits.length; auto.checked = false; place(hits[pos]); e.preventDefault();
	});
})();
</script>
<?php require_once "resources/footer.php"; ?>
