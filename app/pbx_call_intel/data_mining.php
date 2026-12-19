<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_edit = permission_exists('pbx_call_intel_questionnaire_edit');
	$err = '';
	$posted = [];      // rows as typed, shown again when validation fails

	$load = function () use ($database, $domain_uuid) {
		$r = $database->select("select uuid, question, answers, enabled from v_pbx_ci_dm_questions where domain_uuid = :d order by insert_date, uuid", ['d' => $domain_uuid], 'all');
		return is_array($r) ? $r : [];
	};
	$stored = $load();
	$existing = [];
	foreach ($stored as $r) { $a = json_decode((string)$r['answers'], true); $existing[$r['uuid']] = is_array($a) ? array_values($a) : []; }

	if (!empty($_POST) && $can_edit) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: data_mining.php'); exit; }
		$str = function ($k) { $v = $_POST[$k] ?? []; return is_array($v) ? array_map(function ($x) { return is_scalar($x) ? (string)$x : ''; }, array_values($v)) : []; };
		$ids = $str('q_id'); $texts = $str('q_text'); $answers = $str('q_answers'); $enabled = $str('q_enabled');
		$rows = [];
		foreach ($texts as $i => $text) {
			$id = trim($ids[$i] ?? '');
			$rowp = ['id' => $id, 'text' => trim($text), 'answers' => trim($answers[$i] ?? ''), 'enabled' => (($enabled[$i] ?? '1') === '1')];
			$posted[] = $rowp;
			if ($err !== '') continue;
			$n = $i + 1;
			if ($rowp['text'] === '') { $err = "Question $n: the question text is required"; continue; }
			if (mb_strlen($rowp['text']) > 500) { $err = "Question $n: the question may be at most 500 characters"; continue; }
			list($list, $perr) = pci_dm_parse_answers($rowp['answers']);
			if ($perr !== null) { $err = "Question $n: " . $perr; continue; }
			$rows[] = ['id' => (pci_is_uuid($id) && isset($existing[$id])) ? $id : '', 'text' => $rowp['text'], 'answers' => $list, 'enabled' => $rowp['enabled']];
		}
		if ($err === '') {
			$keep = []; $added = 0; $updated = 0; $reset = 0;
			foreach ($rows as $r) {
				if ($r['id'] === '') {
					$u = pci_uuid();
					$database->execute("insert into v_pbx_ci_dm_questions (uuid, domain_uuid, question, answers, enabled, insert_date, update_date) values (:u, :d, :q, cast(:a as jsonb), :e, now(), now())",
						['u' => $u, 'd' => $domain_uuid, 'q' => $r['text'], 'a' => json_encode($r['answers'], JSON_UNESCAPED_UNICODE), 'e' => $r['enabled'] ? 'true' : 'false']);
					$added++; $keep[$u] = true;
				} else {
					$u = $r['id']; $keep[$u] = true;
					$database->execute("update v_pbx_ci_dm_questions set question = :q, answers = cast(:a as jsonb), enabled = :e, update_date = now() where uuid = :u and domain_uuid = :d",
						['q' => $r['text'], 'a' => json_encode($r['answers'], JSON_UNESCAPED_UNICODE), 'e' => $r['enabled'] ? 'true' : 'false', 'u' => $u, 'd' => $domain_uuid]);
					$updated++;
					$old = $existing[$u]; $new = $r['answers'];
					sort($old); sort($new);
					if ($old !== $new) {      // allowed answers changed: stored answers are stale, delete them so the worker re-runs the question
						$database->execute("delete from v_pbx_ci_dm_answers where question_uuid = :u and domain_uuid = :d", ['u' => $u, 'd' => $domain_uuid]);
						$reset++;
					}
				}
			}
			$removed = 0;
			foreach ($existing as $u => $_a) {
				if (isset($keep[$u])) continue;
				$database->execute("delete from v_pbx_ci_dm_answers where question_uuid = :u and domain_uuid = :d", ['u' => $u, 'd' => $domain_uuid]);
				$database->execute("delete from v_pbx_ci_dm_questions where uuid = :u and domain_uuid = :d", ['u' => $u, 'd' => $domain_uuid]);
				$removed++;
			}
			pci_audit($database, $domain_uuid, 'settings', 'data_mining_questions', ['questions' => count($rows), 'added' => $added, 'updated' => $updated, 'removed' => $removed, 'answers_reset' => $reset]);
			message::add('Saved');
			header('Location: data_mining.php'); exit;
		}
	}

	$show = $posted ?: array_map(function ($r) use ($existing) {
		return ['id' => $r['uuid'], 'text' => $r['question'], 'answers' => implode("\n", $existing[$r['uuid']] ?? []), 'enabled' => ($r['enabled'] === true || $r['enabled'] === 't' || $r['enabled'] === '1')];
	}, $stored);
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);

	$dis = $can_edit ? '' : ' disabled';
	$qrow = function ($r) use ($dis) {
		$del = $dis === '' ? '<button type="button" class="ci-btn ci-btn-sm ci-btn-danger ci-dmdel" title="Remove this question" aria-label="Remove this question">&minus;</button>' : '';
		return '<div class="ci-qitem ci-dmrow"><div class="ci-qgrid">'
			. '<div class="ci-qfield ci-qfield-full"><label>Question</label><input class="ci-input" type="text" name="q_text[]" maxlength="500" required value="' . pci_h($r['text']) . '"' . $dis . '></div>'
			. '<div class="ci-qfield"><label>Possible answers (one per line)</label><textarea class="ci-textarea" name="q_answers[]" rows="4" required placeholder="Yes&#10;No&#10;Unclear"' . $dis . '>' . pci_h($r['answers']) . '</textarea><div class="ci-hint">Each line is one possible answer. The AI must choose exactly one line.</div></div>'
			. '<div class="ci-qfield"><label>Enabled</label><label><input type="checkbox" class="ci-dmen"' . ($r['enabled'] ? ' checked' : '') . $dis . '> Enabled</label>'
				. '<input type="hidden" name="q_enabled[]" value="' . ($r['enabled'] ? '1' : '0') . '"' . $dis . '></div>'
			. '<div class="ci-qfield">' . $del . '<input type="hidden" name="q_id[]" value="' . pci_h($r['id']) . '"' . $dis . '></div>'
			. '</div></div>';
	};

	$document['title'] = 'Call Intelligence - data mining';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('questionnaire.php', 'Questionnaire', 'Data Mining Questions'); ?>
<?php echo pci_questionnaire_nav('data_mining.php'); ?>
<?php if ($err !== '') echo '<div class="ci-err">' . pci_h($err) . '</div>'; ?>
<form method="post" class="ci-qform">
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-h"><h2>Data Mining Questions</h2></div><div class="ci-card-b">
	<p class="ci-muted ci-small">The worker answers every eligible call (finished, external, at least 60 seconds) with one AI request that uses all enabled questions. The possible answers are exact choices, one per line: the AI must pick one of them for each question. Reports build automatically from the stored answers. Changing a question's allowed answers discards its stored answers so the worker answers it again.</p>
	<div class="ci-qrows"><?php foreach ($show as $r) echo $qrow($r); ?></div>
	<template class="ci-qtpl"><?php echo $qrow(['id' => '', 'text' => '', 'answers' => "Yes\nNo\nUnclear", 'enabled' => true]); ?></template>
	<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
	<?php if ($can_edit) echo '<div class="ci-qactions"><button type="button" class="ci-btn ci-dmadd">+ Add question</button><button type="submit" class="ci-btn ci-btn-primary">Save</button></div>'; ?>
</div></section></div>
</form>
<?php echo pci_page_close(); ?>
<script>
(function () {
	document.addEventListener('click', function (e) {
		var t = e.target;
		var del = t.closest ? t.closest('.ci-dmdel') : null;
		if (del) { var r = del.closest('.ci-dmrow'); if (r && r.parentNode) r.parentNode.removeChild(r); return; }
		var add = t.closest ? t.closest('.ci-dmadd') : null;
		if (add) {
			var f = add.closest('form'), tpl = f.querySelector('template.ci-qtpl'), box = f.querySelector('.ci-qrows');
			if (!tpl || !box) return;
			var d = document.createElement('div'); d.innerHTML = tpl.innerHTML.trim();
			var row = d.querySelector('.ci-dmrow') || d.firstElementChild;
			box.appendChild(row);
			var inp = row.querySelector('input[type=text]'); if (inp) inp.focus();
		}
	});
	document.addEventListener('change', function (e) {
		var c = e.target;
		if (!c.classList || !c.classList.contains('ci-dmen')) return;
		var h = c.closest('.ci-qfield').querySelector('input[type=hidden]');
		if (h) h.value = c.checked ? '1' : '0';
	});
})();
</script>
<?php require_once "resources/footer.php"; ?>
