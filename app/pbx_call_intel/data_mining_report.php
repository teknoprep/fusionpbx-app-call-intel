<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/report_agents.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$own_domain = $_SESSION['domain_uuid'];
	$domain_uuid = $own_domain;
	if (permission_exists('domain_all') && isset($_GET['domain']) && is_string($_GET['domain']) && pci_is_uuid($_GET['domain'])) {
		$n = $database->select("select count(*) from v_pbx_ci_settings where domain_uuid = :d", ['d' => $_GET['domain']], 'column');
		if ((int)$n > 0) $domain_uuid = strtolower($_GET['domain']);
	}
	$can_review = permission_exists('pbx_call_intel_review');

	$ok = function ($v) { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); };
	$to = (isset($_GET['to']) && $ok($_GET['to'])) ? $_GET['to'] : date('Y-m-d');
	$from = (isset($_GET['from']) && $ok($_GET['from'])) ? $_GET['from'] : date('Y-m-d', strtotime('-29 days'));
	if ($from > $to) { $x = $from; $from = $to; $to = $x; }

	$agent_state = pci_report_agent_state($database, $domain_uuid);
	$base_q = ['from' => $from, 'to' => $to];
	if ($domain_uuid !== $own_domain) $base_q['domain'] = $domain_uuid;
	if ($agent_state['filter']) $base_q['agents'] = $agent_state['param'];
	$back = 'data_mining_reports.php?' . http_build_query($base_q);
	$url = function ($extra = []) use ($base_q) { return 'data_mining_report.php?' . http_build_query(array_merge($base_q, $extra)); };

	$qid = (isset($_GET['question']) && is_string($_GET['question']) && pci_is_uuid($_GET['question'])) ? strtolower($_GET['question']) : '';
	$answer = (isset($_GET['answer']) && is_string($_GET['answer'])) ? mb_substr(trim($_GET['answer']), 0, 200) : null;
	$page = (isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page']) && (int)$_GET['page'] > 0) ? min((int)$_GET['page'], 100000) : 1;
	$per = 25;
	$this_url = $url(['question' => $qid, 'answer' => (string)$answer, 'page' => $page]);

	// review actions (same rules as review.php): mark reviewed, remove from review, restore
	$act = '';
	if (!empty($_POST['mark_one'])) $act = 'mark';
	elseif (!empty($_POST['remove_one'])) $act = 'remove';
	elseif (!empty($_POST['restore_one'])) $act = 'restore';
	if ($act !== '') {
		$token = new token;
		if (!$can_review) { message::add('Not allowed to manage reviews', 'negative'); }
		elseif (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); }
		else {
			$key = $act === 'mark' ? 'mark_one' : ($act === 'remove' ? 'remove_one' : 'restore_one');
			$cid = (string)($_POST[$key] ?? '');
			$by = $_SESSION['username'] ?? 'unknown';
			$done = 0; $why = '';
			if (!pci_is_uuid($cid)) $why = 'invalid call';
			elseif ($act === 'mark') {
				$sc = $database->select("select s.uuid, s.reviewed_at from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
					where s.call_uuid = :c and s.domain_uuid = :d and c.status = 'done' and c.review_removed_at is null order by s.insert_date desc limit 1", ['c' => $cid, 'd' => $domain_uuid], 'row');
				if (empty($sc['uuid'])) $why = 'no score or removed';
				elseif (!empty($sc['reviewed_at'])) $why = 'already reviewed';
				else {
					$database->execute("update v_pbx_ci_scores set reviewed_at = now(), reviewed_by = :by, update_date = now() where uuid = :u and domain_uuid = :d and reviewed_at is null",
						['by' => $by, 'u' => $sc['uuid'], 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_mark', 'v_pbx_ci_scores:' . $sc['uuid'], ['call' => $cid, 'reviewed_by' => $by]);
					$done = 1;
				}
			} elseif ($act === 'remove') {
				$sc = $database->select("select s.uuid from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
					where s.call_uuid = :c and s.domain_uuid = :d and c.status = 'done' and c.review_removed_at is null order by s.insert_date desc limit 1", ['c' => $cid, 'd' => $domain_uuid], 'row');
				if (empty($sc['uuid'])) $why = 'no score or already removed';
				else {
					$database->execute("update v_pbx_ci_calls set review_removed_at = now(), review_removed_by = :by, update_date = now()
						where uuid = :c and domain_uuid = :d and review_removed_at is null", ['by' => $by, 'c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_remove', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'removed_by' => $by]);
					$done = 1;
				}
			} else {
				$c = $database->select("select uuid from v_pbx_ci_calls where uuid = :c and domain_uuid = :d and status = 'done' and review_removed_at is not null", ['c' => $cid, 'd' => $domain_uuid], 'row');
				if (empty($c['uuid'])) $why = 'not removed';
				else {
					$database->execute("update v_pbx_ci_calls set review_removed_at = null, review_removed_by = null, update_date = now()
						where uuid = :c and domain_uuid = :d and review_removed_at is not null", ['c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_restore', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'restored_by' => $by]);
					$done = 1;
				}
			}
			if ($done) message::add($act === 'mark' ? 'Marked reviewed' : ($act === 'remove' ? 'Removed from review' : 'Restored to review'));
			else message::add('Nothing changed (' . $why . ')', 'negative');
		}
		header('Location: ' . $this_url); exit;
	}

	$question = ($qid !== '') ? $database->select("select uuid, question, answers from v_pbx_ci_dm_questions where uuid = :q and domain_uuid = :d", ['q' => $qid, 'd' => $domain_uuid], 'row') : null;
	$pool_where = " c.domain_uuid = :d and c.start_stamp >= cast(:f as date) and c.start_stamp < cast(:t as date) + 1 and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$pool_p = ['d' => $domain_uuid, 'f' => $from, 't' => $to];
	$pool_where .= pci_report_agent_sql_filter($agent_state, $pool_p, 'c.agent_extension', 'ag');
	$pool = (int)$database->select("select count(*) from v_pbx_ci_calls c where" . $pool_where, $pool_p, 'column');

	$total = 0; $pages = 1; $rows = [];
	if ($question && $answer !== null && $answer !== '') {
		$dp = array_merge($pool_p, ['q' => $question['uuid'], 'ans' => $answer]);
		$cond = " a.question_uuid = :q and a.domain_uuid = :d and a.answer = :ans and" . $pool_where;
		$total = (int)$database->select("select count(*) from v_pbx_ci_dm_answers a join v_pbx_ci_calls c on c.uuid = a.call_uuid where" . $cond, $dp, 'column');
		$pages = max(1, (int)ceil($total / $per));
		if ($page > $pages) $page = $pages;
		$this_url = $url(['question' => $qid, 'answer' => (string)$answer, 'page' => $page]);
		$rows = $database->select("select c.uuid, c.start_stamp, c.agent_extension, c.direction, a.answer, a.evidence, a.reason,
				s.total_score, s.grade, s.reviewed_at, s.reviewed_by, c.review_removed_at, c.review_removed_by, e.agent_name, tl.agent_label
			from v_pbx_ci_dm_answers a join v_pbx_ci_calls c on c.uuid = a.call_uuid
			left join lateral (select total_score, grade, reviewed_at, reviewed_by from v_pbx_ci_scores where call_uuid = c.uuid order by insert_date desc limit 1) s on true
			left join lateral (select effective_caller_id_name agent_name from v_extensions where domain_uuid = c.domain_uuid and extension = c.agent_extension limit 1) e on true
			left join lateral (select agent_label from v_pbx_ci_transcripts where call_uuid = c.uuid order by insert_date desc limit 1) tl on true
			where" . $cond . " order by (case when s.reviewed_at is not null or c.review_removed_at is not null then 1 else 0 end) asc, c.start_stamp desc, c.uuid limit " . (int)$per . " offset " . (int)(($page - 1) * $per), $dp, 'all');
		if (!is_array($rows)) $rows = [];
	}

	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$document['title'] = 'Call Intelligence - data mining report';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('data_mining_reports.php', 'Data Mining', 'Data Mining Reports'); ?>
<?php echo pci_dm_nav('data_mining_reports.php'); ?>
<div class="ci-grid" style="margin-bottom:12px"><div class="ci-c12" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
	<a class="ci-btn ci-btn-sm" href="<?php echo pci_h($back); ?>">&larr; Return</a>
	<form method="get" style="display:flex;gap:8px;align-items:end;margin:0">
		<input type="hidden" name="from" value="<?php echo pci_h($from); ?>"><input type="hidden" name="to" value="<?php echo pci_h($to); ?>">
		<?php if ($domain_uuid !== $own_domain) echo '<input type="hidden" name="domain" value="' . pci_h($domain_uuid) . '">'; ?>
		<?php if ($qid !== '') echo '<input type="hidden" name="question" value="' . pci_h($qid) . '">'; ?>
		<?php if ($answer !== null) echo '<input type="hidden" name="answer" value="' . pci_h((string)$answer) . '">'; ?>
		<?php echo pci_report_agent_dropdown($agent_state); ?>
		<button type="submit" class="ci-btn ci-btn-sm">Apply</button>
	</form>
	<span class="ci-muted ci-small"><?php echo pci_h($from); ?> to <?php echo pci_h($to); ?> · <?php echo (int)$pool; ?> eligible calls in pool</span>
</div></div>
<?php
	if (!$question) {
		echo '<div class="ci-grid">' . pci_card('Question not found', '<p class="ci-muted">This data mining question does not exist for this domain. <a href="' . pci_h($back) . '">Return to Data Mining Reports</a>.</p>') . '</div>';
	} elseif ($answer === null || $answer === '') {
		echo '<div class="ci-grid">' . pci_card($question['question'], '<p class="ci-muted">No answer was chosen. <a href="' . pci_h($back) . '">Return to Data Mining Reports</a>.</p>') . '</div>';
	} else {
		$allowed = json_decode((string)$question['answers'], true);
		if (!is_array($allowed)) $allowed = [];
		$is_other = !in_array($answer, $allowed, true);
		$pager = '<div class="ci-pager"><span>Page ' . (int)$page . ' of ' . (int)$pages . ' (' . (int)$total . ' calls)</span>';
		if ($page > 1) $pager .= '<a href="' . pci_h($url(['question' => $question['uuid'], 'answer' => $answer, 'page' => $page - 1])) . '">&laquo; Prev</a>';
		if ($page < $pages) $pager .= '<a href="' . pci_h($url(['question' => $question['uuid'], 'answer' => $answer, 'page' => $page + 1])) . '">Next &raquo;</a>';
		$pager .= '</div>';
		ob_start();
		echo '<p class="ci-muted">Answer: <b>' . pci_h($answer) . '</b>' . ($is_other ? ' ' . pci_tag('stale / other', '', 'Not in the current allowed answers') : '')
			. ' · ' . (int)$total . ' calls' . ($pool > 0 ? ' (' . number_format(100 * $total / $pool, 1) . '% of the pool)' : '')
			. '. Reviewed or removed calls stay visible, greyed out, and are sorted to the bottom.</p>';
		echo $pager;
		echo '<div class="ci-tablewrap"><table class="ci-table"><thead><tr><th>Start</th><th>Agent</th><th>Direction</th><th>Score</th><th>Answer</th><th>Evidence</th><th>Reason</th><th>Review</th>' . ($can_review ? '<th>Action</th>' : '') . '</tr></thead><tbody>';
		foreach ($rows as $r) {
			$ext = trim((string)$r['agent_extension']); $suffix = $ext !== '' ? ' (' . $ext . ')' : '';
			$label = trim((string)$r['agent_label']); $name = trim((string)$r['agent_name']);
			$who = $name !== '' ? $name . $suffix : (($label !== '' && $label !== 'Agent') ? $label . $suffix : ($ext !== '' ? $ext : 'Agent'));
			$ev = json_decode((string)$r['evidence'], true);
			$ev = is_array($ev) ? array_filter(array_map(function ($x) { return is_scalar($x) ? trim((string)$x) : ''; }, $ev), function ($x) { return $x !== ''; }) : [];
			$snip = $ev ? mb_strimwidth(implode(' / ', $ev), 0, 220, '…') : '';
			$score = $r['total_score'] === null ? '<span class="ci-muted">&ndash;</span>' : pci_grade_badge($r['grade'] ?: '') . ' <span class="ci-muted">' . pci_h(number_format((float)$r['total_score'], 1)) . '</span>';
			$reviewed = !empty($r['reviewed_at']); $removed = !empty($r['review_removed_at']); $seen = $reviewed || $removed;
			$state = $removed
				? pci_tag('Removed', '', 'Removed by ' . (string)$r['review_removed_by'] . ' on ' . substr((string)$r['review_removed_at'], 0, 10))
				: ($reviewed ? pci_tag('Reviewed', '', 'Reviewed by ' . (string)$r['reviewed_by'] . ' on ' . substr((string)$r['reviewed_at'], 0, 10)) : '<span class="ci-muted">To review</span>');
			$action = '';
			if ($can_review) {
				if ($removed) {
					$action = '<form method="post" action="' . pci_h($this_url) . '" class="ci-rowact"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
						. '<button type="submit" name="restore_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm">Restore</button></form>';
				} else {
					if (!$reviewed) $action .= '<form method="post" action="' . pci_h($this_url) . '" class="ci-rowact"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
						. '<button type="submit" name="mark_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm ci-btn-primary">Mark reviewed</button></form>';
					$action .= '<form method="post" action="' . pci_h($this_url) . '" class="ci-rowact"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">'
						. '<button type="submit" name="remove_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm" onclick="return confirm(\'Remove this call from review? The call, recording, transcript and score are kept.\');">Remove</button></form>';
				}
			}
			echo '<tr' . ($seen ? ' class="ci-dm-seen"' : '') . '><td class="ci-nw"><a href="call.php?id=' . pci_h(urlencode($r['uuid'])) . '">' . pci_h(substr((string)$r['start_stamp'], 0, 16)) . '</a></td>'
				. '<td>' . pci_h($who) . '</td><td>' . pci_h(ucfirst((string)$r['direction'])) . '</td><td class="ci-nw">' . $score . '</td>'
				. '<td>' . pci_h($r['answer']) . '</td><td title="' . pci_h(implode("\n", $ev)) . '">' . pci_h($snip) . '</td><td>' . pci_h(mb_strimwidth((string)$r['reason'], 0, 240, '…')) . '</td>'
				. '<td class="ci-nw">' . $state . '</td>' . ($can_review ? '<td class="ci-nw"><div class="ci-rowacts">' . $action . '</div></td>' : '') . '</tr>';
		}
		if (!$rows) echo '<tr><td colspan="' . ($can_review ? '9' : '8') . '" class="ci-empty">No calls with this answer in this date range.</td></tr>';
		echo '</tbody></table></div>' . $pager;
		echo pci_card($question['question'], ob_get_clean(), 'ci-c12 ci-flat');
	}
	echo pci_page_close();
	require_once "resources/footer.php";
?>
