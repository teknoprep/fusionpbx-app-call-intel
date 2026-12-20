<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/word_labels.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_edit = permission_exists('pbx_call_intel_questionnaire_edit');
	$err = '';
	$err_rule = '';       // uuid of the rule whose save failed, or 'new'
	$posted = [];         // fields as typed, shown again when validation fails

	// read + validate one rule from the POST; -> [fields|null, error]
	$read_rule = function () {
		$sv = function ($k) { return is_scalar($_POST[$k] ?? null) ? trim((string)$_POST[$k]) : ''; };
		$f = ['name' => $sv('name'), 'short_label' => $sv('short_label'), 'phrases_raw' => is_scalar($_POST['phrases'] ?? null) ? (string)$_POST['phrases'] : '', 'scope' => $sv('scope'),
			'used_points' => $sv('used_points'), 'weight' => $sv('weight'), 'enabled' => !empty($_POST['enabled'])];
		if ($f['name'] === '') return [$f, 'The rule needs a name'];
		if (mb_strlen($f['name']) > 120) return [$f, 'The name may be at most 120 characters'];
		if ($f['short_label'] === '') return [$f, 'The rule needs a one-word short ID'];
		if (!pci_valid_short_label($f['short_label'])) return [$f, 'Short ID must be one word: letters, numbers, - or _ (max 24 characters)'];
		[$phr, $pe] = pci_parse_phrases($f['phrases_raw']);
		if ($pe !== null) return [$f, ucfirst($pe)];
		if (!in_array($f['scope'], ['agent', 'customer', 'both'], true)) return [$f, 'Scope must be agent, customer or both'];
		if (!is_numeric($f['used_points']) || (float)$f['used_points'] < 0 || (float)$f['used_points'] > 100) return [$f, 'Score if used must be a number from 0 to 100'];
		if (!is_numeric($f['weight']) || (float)$f['weight'] <= 0 || (float)$f['weight'] > 100000) return [$f, 'Weight must be a number greater than 0'];
		$f['phrases'] = $phr; $f['used_points'] = round((float)$f['used_points'], 1); $f['weight'] = round((float)$f['weight'], 2);
		return [$f, ''];
	};

	if (!empty($_POST) && $can_edit) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: word_usage.php'); exit; }
		$action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
		$rid = is_scalar($_POST['uuid'] ?? null) ? strtolower((string)$_POST['uuid']) : '';
		if ($action === 'delete') {
			$rule = pci_is_uuid($rid) ? $database->select("select uuid, name from v_pbx_ci_word_rules where uuid = :u and domain_uuid = :d", ['u' => $rid, 'd' => $domain_uuid], 'row') : null;
			if (empty($rule['uuid'])) { message::add('Rule not found', 'negative'); header('Location: word_usage.php'); exit; }
			$key = 'word:' . $rule['uuid'];
			$aff = $database->select("select distinct score_uuid from v_pbx_ci_score_items where item_key = :k and domain_uuid = :d", ['k' => $key, 'd' => $domain_uuid], 'all');
			$aff = array_column(is_array($aff) ? $aff : [], 'score_uuid');
			$database->execute("delete from v_pbx_ci_score_items where item_key = :k and domain_uuid = :d", ['k' => $key, 'd' => $domain_uuid]);
			$database->execute("delete from v_pbx_ci_word_results where rule_uuid = :u and domain_uuid = :d", ['u' => $rule['uuid'], 'd' => $domain_uuid]);
			$database->execute("delete from v_pbx_ci_word_rules where uuid = :u and domain_uuid = :d", ['u' => $rule['uuid'], 'd' => $domain_uuid]);
			pci_recompute_scores($database, $domain_uuid, $aff);
			pci_audit($database, $domain_uuid, 'word_rules_delete', $rule['uuid'], ['name' => $rule['name'], 'scores_recomputed' => count($aff)]);
			message::add('Rule deleted');
			header('Location: word_usage.php'); exit;
		}
		if ($action === 'save' || $action === 'add') {
			[$f, $err] = $read_rule();
			if ($err === '') {
				$pj = json_encode($f['phrases'], JSON_UNESCAPED_UNICODE);
				$exclude_uuid = ($action === 'save' && pci_is_uuid($rid)) ? $rid : '00000000-0000-0000-0000-000000000000';
				$dups = (int)$database->select("select count(*) from v_pbx_ci_word_rules where domain_uuid = :d and lower(short_label) = lower(:sl) and uuid <> :u",
					['d' => $domain_uuid, 'sl' => $f['short_label'], 'u' => $exclude_uuid], 'column');
				if ($dups > 0) { $err = 'Another rule already uses that short ID'; }
				if ($err === '' && $action === 'add') {
					$nrules = (int)$database->select("select count(*) from v_pbx_ci_word_rules where domain_uuid = :d", ['d' => $domain_uuid], 'column');
					if ($nrules >= 100) { $err = 'At most 100 word rules'; }
					else {
						$rid = pci_uuid();
						$database->execute("insert into v_pbx_ci_word_rules (uuid, domain_uuid, name, short_label, phrases, scope, used_points, weight, enabled, insert_date, update_date)
							values (:u, :d, :n, :sl, cast(:p as jsonb), :s, :up, :w, :e, now(), now())",
							['u' => $rid, 'd' => $domain_uuid, 'n' => $f['name'], 'sl' => $f['short_label'], 'p' => $pj, 's' => $f['scope'], 'up' => $f['used_points'], 'w' => $f['weight'], 'e' => $f['enabled'] ? 'true' : 'false']);
					}
				} elseif ($err === '') {
					$exists = pci_is_uuid($rid) ? $database->select("select count(*) from v_pbx_ci_word_rules where uuid = :u and domain_uuid = :d", ['u' => $rid, 'd' => $domain_uuid], 'column') : 0;
					if (!(int)$exists) { $err = 'Rule not found'; }
					else {
						$database->execute("update v_pbx_ci_word_rules set name = :n, short_label = :sl, phrases = cast(:p as jsonb), scope = :s, used_points = :up, weight = :w, enabled = :e, update_date = now()
							where uuid = :u and domain_uuid = :d",
							['u' => $rid, 'd' => $domain_uuid, 'n' => $f['name'], 'sl' => $f['short_label'], 'p' => $pj, 's' => $f['scope'], 'up' => $f['used_points'], 'w' => $f['weight'], 'e' => $f['enabled'] ? 'true' : 'false']);
					}
				}
				if ($err === '') {
					pci_audit($database, $domain_uuid, 'word_rules_save', $rid, ['name' => $f['name'], 'short_label' => $f['short_label'], 'scope' => $f['scope'], 'used_points' => $f['used_points'], 'weight' => $f['weight'],
						'enabled' => $f['enabled'], 'phrases' => count($f['phrases']), 'new' => $action === 'add']);
					message::add($action === 'add' ? 'Rule added' : 'Rule saved');
					header('Location: word_usage.php'); exit;
				}
			}
			$err_rule = $action === 'add' ? 'new' : $rid;
			$posted = $f;
		}
	}

	$rules = $database->select("select uuid, name, short_label, phrases, scope, used_points, weight, enabled from v_pbx_ci_word_rules where domain_uuid = :d order by insert_date, uuid", ['d' => $domain_uuid], 'all');
	if (!is_array($rules)) $rules = [];
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$dis = $can_edit ? '' : ' disabled';
	$num = function ($v) { $s = rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); return $s === '' ? '0' : $s; };

	// one rule form; $r: name, phrases_raw, scope, used_points, weight, enabled
	$rule_form = function ($r, $uuid, $is_new) use ($token, $dis, $can_edit) {
		$sc = (string)($r['scope'] ?? 'agent');
		$h = '<form method="post" class="ci-wrule"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
			. '<input type="hidden" name="uuid" value="' . pci_h($uuid) . '">'
			. '<div class="ci-qgrid ci-wgrid">'
			. '<div class="ci-qfield"><label>Rule name</label><input class="ci-input" type="text" name="name" maxlength="120" value="' . pci_h($r['name'] ?? '') . '" required' . $dis . '></div>'
			. '<div class="ci-qfield"><label>Short ID (one word)</label><input class="ci-input" type="text" name="short_label" maxlength="24" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,23}" value="' . pci_h($r['short_label'] ?? '') . '" placeholder="e.g. Fillers" required' . $dis . '><div class="ci-hint">Shown in reports as the one-word ID for this rule.</div></div>'
			. '<div class="ci-qfield"><label>Who is checked</label><select class="ci-select" name="scope"' . $dis . '>'
				. '<option value="agent"' . ($sc === 'agent' ? ' selected' : '') . '>Agent</option><option value="customer"' . ($sc === 'customer' ? ' selected' : '') . '>Customer</option><option value="both"' . ($sc === 'both' ? ' selected' : '') . '>Both</option></select></div>'
			. '<div class="ci-qfield"><label>Status</label><label class="ci-check"><input type="checkbox" name="enabled" value="1"' . (!empty($r['enabled']) ? ' checked' : '') . $dis . '> Enabled</label></div>'
			. '<div class="ci-qfield ci-qfield-full"><label>Words or phrases (comma or one per line)</label><textarea class="ci-textarea" name="phrases" rows="3" required' . $dis . '>' . pci_h($r['phrases_raw'] ?? '') . '</textarea></div>'
			. '<div class="ci-qfield"><label>Score if used (0&ndash;100)</label><input class="ci-input" type="number" min="0" max="100" step="0.1" name="used_points" value="' . pci_h($r['used_points'] ?? 0) . '" required' . $dis . '><div class="ci-hint">Not used scores 100 &minus; this.</div></div>'
			. '<div class="ci-qfield"><label>Weight</label><input class="ci-input" type="number" min="0.01" max="100000" step="0.5" name="weight" value="' . pci_h($r['weight'] ?? 1) . '" required' . $dis . '></div>'
			. '</div>';
		if ($can_edit) {
			$h .= '<div class="ci-qactions">';
			if ($is_new) $h .= '<button type="submit" name="action" value="add" class="ci-btn ci-btn-primary">Add rule</button>';
			else $h .= '<button type="submit" name="action" value="save" class="ci-btn ci-btn-primary">Save</button>'
				. '<button type="submit" name="action" value="delete" class="ci-btn ci-btn-danger" onclick="return confirm(\'Delete this rule, its results and its score items? Affected call scores are recalculated.\');">Delete</button>';
			$h .= '</div>';
		}
		return $h . '</form>';
	};

	$document['title'] = 'Call Intelligence - word usage';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('questionnaire.php', 'Questionnaire', 'Word usage rules'); ?>
<?php echo pci_questionnaire_nav('word_usage.php'); ?>
<?php if ($err !== '') echo '<div class="ci-err">' . pci_h($err) . '</div>'; ?>
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-h"><h2>How word usage is scored</h2></div><div class="ci-card-b ci-explain">
	<p>Word rules score every call locally from its transcript: no AI is involved. A rule lists words or phrases and says whose speech to check (agent, customer or both). Matching ignores case and punctuation and compares whole words, so <i>unfortunately</i> does not match inside another word; a phrase must be spoken in a row by the same speaker.</p>
	<div class="ci-help-grid">
		<div class="ci-help-step"><h3>1. Used or not used</h3><p>If at least one listed word or phrase is found, the rule counts as <b>used</b>.</p></div>
		<div class="ci-help-step"><h3>2. Points</h3><p>Used = the <b>Score if used</b> value. Not used = 100 &minus; that value. So 0 penalises using the words (for example &ldquo;unfortunately&rdquo;) and 100 rewards using them (for example &ldquo;thank you&rdquo;).</p></div>
		<div class="ci-help-step"><h3>3. Weight</h3><p>Weight works like a question's weight: the rule joins the questionnaire items in the weighted mean that makes the call score. If the checked side never speaks, the rule is N/A and drops out.</p></div>
	</div>
	<p class="ci-muted ci-small">Saving a rule re-evaluates existing calls; scores refresh within about a minute.</p>
</div></section></div>
<?php
	echo '<div class="ci-grid">';
	foreach ($rules as $r) {
		$mine = ($err_rule === strtolower((string)$r['uuid']) && $posted);
		$ph = json_decode((string)$r['phrases'], true);
		$vals = $mine ? $posted : ['name' => $r['name'], 'short_label' => $r['short_label'] ?? '', 'phrases_raw' => implode("\n", is_array($ph) ? array_map('strval', $ph) : []), 'scope' => $r['scope'],
			'used_points' => $num($r['used_points']), 'weight' => $num($r['weight']), 'enabled' => ($r['enabled'] === true || $r['enabled'] === 't' || $r['enabled'] === '1')];
		echo pci_card($r['name'], $rule_form($vals, $r['uuid'], false), 'ci-c12');
	}
	if (!$rules) echo pci_card('No word rules yet', '<p class="ci-muted">Add a rule below to start scoring word usage.</p>', 'ci-c12');
	if ($can_edit) {
		$nv = ($err_rule === 'new' && $posted) ? $posted : ['name' => '', 'short_label' => '', 'phrases_raw' => '', 'scope' => 'agent', 'used_points' => 0, 'weight' => 1, 'enabled' => true];
		echo pci_card('Add rule', $rule_form($nv, '', true), 'ci-c12');
	}
	echo '</div>';
	echo pci_page_close();
	require_once "resources/footer.php";
?>
