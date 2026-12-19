<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_review = permission_exists('pbx_call_intel_review');

	//request values (GET filters; the POST carries the same filters in "qs" so the list comes back as it was)
	$gs = function ($k) { return (isset($_GET[$k]) && is_string($_GET[$k])) ? trim($_GET[$k]) : ''; };
	$vd = function ($v) { return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : ''; };

	//review actions (POST: permission + FusionPBX CSRF token, one audit row per call)
	$do_mark = !empty($_POST['mark_one']) || !empty($_POST['mark_selected']);
	$do_remove = !empty($_POST['remove_one']) || !empty($_POST['remove_selected']);
	$do_restore = !empty($_POST['restore_one']) || !empty($_POST['restore_selected']);
	$do_agent = !empty($_POST['agent_review_one']) || !empty($_POST['agent_review_selected']);
	$do_clear = !empty($_POST['clear_agent_one']) || !empty($_POST['clear_agent_selected']);
	if ($do_mark || $do_remove || $do_restore || $do_agent || $do_clear) {
		parse_str((string)($_POST['qs'] ?? ''), $back); $back = is_array($back) ? array_filter($back, 'is_scalar') : [];
		$dest = 'review.php' . ($back ? '?' . http_build_query($back) : '');
		$token = new token;
		if (!$can_review) { message::add('Not allowed to manage reviews', 'negative'); }
		elseif (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); }
		else {
			$one_key = $do_mark ? 'mark_one' : ($do_remove ? 'remove_one' : ($do_agent ? 'agent_review_one' : ($do_clear ? 'clear_agent_one' : 'restore_one')));
			$ids = !empty($_POST[$one_key]) ? [(string)$_POST[$one_key]] : (is_array($_POST['calls'] ?? null) ? array_slice(array_map('strval', array_filter($_POST['calls'], 'is_scalar')), 0, 200) : []);
			$by = $_SESSION['username'] ?? 'unknown';
			$done = 0; $skipped = 0;
			foreach (array_unique($ids) as $cid) {
				if (!pci_is_uuid($cid)) { $skipped++; continue; }
				if ($do_mark) {
					$sc = $database->select("select s.uuid, s.reviewed_at from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
						where s.call_uuid = :c and s.domain_uuid = :d and c.status = 'done' and c.review_removed_at is null order by s.insert_date desc limit 1", ['c' => $cid, 'd' => $domain_uuid], 'row');
					if (empty($sc['uuid'])) { $skipped++; continue; }   // no score row
					$flagged = (int)$database->select("select count(*) from v_pbx_ci_calls where uuid = :c and domain_uuid = :d and agent_review_at is not null", ['c' => $cid, 'd' => $domain_uuid], 'column') > 0;
					if (!empty($sc['reviewed_at']) && !$flagged) { $skipped++; continue; }   // already reviewed and not flagged: nothing to do
					if (empty($sc['reviewed_at'])) {
						$database->execute("update v_pbx_ci_scores set reviewed_at = now(), reviewed_by = :by, update_date = now() where uuid = :u and domain_uuid = :d and reviewed_at is null",
							['by' => $by, 'u' => $sc['uuid'], 'd' => $domain_uuid]);
						pci_audit($database, $domain_uuid, 'review_mark', 'v_pbx_ci_scores:' . $sc['uuid'], ['call' => $cid, 'reviewed_by' => $by]);
					}
					if ($flagged) {   // marking reviewed takes the call out of Needs Agent Review
						$database->execute("update v_pbx_ci_calls set agent_review_at = null, agent_review_by = null, update_date = now() where uuid = :c and domain_uuid = :d", ['c' => $cid, 'd' => $domain_uuid]);
						pci_audit($database, $domain_uuid, 'review_agent_clear', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'cleared_by' => $by, 'via' => 'mark_reviewed']);
					}
					$done++;
				} elseif ($do_agent) {
					$call = $database->select("select uuid from v_pbx_ci_calls where uuid = :c and domain_uuid = :d and status = 'done' and review_removed_at is null and agent_review_at is null", ['c' => $cid, 'd' => $domain_uuid], 'row');
					if (empty($call['uuid'])) { $skipped++; continue; }
					$database->execute("update v_pbx_ci_calls set agent_review_at = now(), agent_review_by = :by, update_date = now()
						where uuid = :c and domain_uuid = :d and agent_review_at is null", ['by' => $by, 'c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_needs_agent', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'flagged_by' => $by]);
					$done++;
				} elseif ($do_clear) {
					$call = $database->select("select uuid from v_pbx_ci_calls where uuid = :c and domain_uuid = :d and agent_review_at is not null", ['c' => $cid, 'd' => $domain_uuid], 'row');
					if (empty($call['uuid'])) { $skipped++; continue; }
					$database->execute("update v_pbx_ci_calls set agent_review_at = null, agent_review_by = null, update_date = now() where uuid = :c and domain_uuid = :d and agent_review_at is not null", ['c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_agent_clear', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'cleared_by' => $by]);
					$done++;
				} elseif ($do_remove) {
					$sc = $database->select("select s.uuid from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
						where s.call_uuid = :c and s.domain_uuid = :d and c.status = 'done' and c.review_removed_at is null order by s.insert_date desc limit 1", ['c' => $cid, 'd' => $domain_uuid], 'row');
					if (empty($sc['uuid'])) { $skipped++; continue; }   // no scored call, or already removed
					$database->execute("update v_pbx_ci_calls set review_removed_at = now(), review_removed_by = :by, update_date = now()
						where uuid = :c and domain_uuid = :d and review_removed_at is null", ['by' => $by, 'c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_remove', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'removed_by' => $by]);
					$done++;
				} else {
					$call = $database->select("select uuid from v_pbx_ci_calls where uuid = :c and domain_uuid = :d and status = 'done' and review_removed_at is not null", ['c' => $cid, 'd' => $domain_uuid], 'row');
					if (empty($call['uuid'])) { $skipped++; continue; }
					$database->execute("update v_pbx_ci_calls set review_removed_at = null, review_removed_by = null, update_date = now()
						where uuid = :c and domain_uuid = :d and review_removed_at is not null", ['c' => $cid, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'review_restore', 'v_pbx_ci_calls:' . $cid, ['call' => $cid, 'restored_by' => $by]);
					$done++;
				}
			}
			if ($do_mark) {
				if ($done > 0) message::add('Marked ' . $done . ' call' . ($done === 1 ? '' : 's') . ' reviewed' . ($skipped ? ' (' . $skipped . ' skipped: no score or already reviewed)' : ''));
				else message::add($ids ? 'Nothing marked (' . $skipped . ' skipped: no score or already reviewed)' : 'No calls selected', 'negative');
			} elseif ($do_agent) {
				if ($done > 0) message::add('Flagged ' . $done . ' call' . ($done === 1 ? '' : 's') . ' as needing agent review' . ($skipped ? ' (' . $skipped . ' skipped: removed, not done or already flagged)' : ''));
				else message::add($ids ? 'Nothing flagged (' . $skipped . ' skipped: removed, not done or already flagged)' : 'No calls selected', 'negative');
			} elseif ($do_clear) {
				if ($done > 0) message::add('Cleared agent review on ' . $done . ' call' . ($done === 1 ? '' : 's') . ($skipped ? ' (' . $skipped . ' skipped: not flagged)' : ''));
				else message::add($ids ? 'Nothing cleared (' . $skipped . ' skipped: not flagged)' : 'No calls selected', 'negative');
			} elseif ($do_remove) {
				if ($done > 0) message::add('Removed ' . $done . ' call' . ($done === 1 ? '' : 's') . ' from review' . ($skipped ? ' (' . $skipped . ' skipped: no score or already removed)' : ''));
				else message::add($ids ? 'Nothing removed (' . $skipped . ' skipped: no score or already removed)' : 'No calls selected', 'negative');
			} else {
				if ($done > 0) message::add('Restored ' . $done . ' call' . ($done === 1 ? '' : 's') . ' to review' . ($skipped ? ' (' . $skipped . ' skipped: not removed)' : ''));
				else message::add($ids ? 'Nothing restored (' . $skipped . ' skipped: not removed)' : 'No calls selected', 'negative');
			}
		}
		header('Location: ' . $dest); exit;
	}

	//filters
	$q = mb_substr($gs('q'), 0, 100);
	$from = $vd($gs('from')); $to = $vd($gs('to'));
	$agent = preg_replace('/[^0-9A-Za-z_*#+-]/', '', $gs('agent'));
	$grade = in_array($gs('grade'), ['A', 'B', 'C', 'D', 'F'], true) ? $gs('grade') : '';
	$resolved = in_array($gs('resolved'), ['yes', 'no', 'unclear'], true) ? $gs('resolved') : '';
	$sentf = in_array($gs('sent'), ['pos', 'neu', 'neg'], true) ? $gs('sent') : '';
	$cat = mb_substr($gs('cat'), 0, 100);
	$topicf = mb_substr($gs('topic'), 0, 200);
	$below = is_numeric($gs('below')) ? (float)$gs('below') : null;
	$t_unres = $gs('unres') === '1'; $t_neg = $gs('neg') === '1'; $t_emp = $gs('emp') === '1'; $t_alert = $gs('alert') === '1';
	$tab = in_array($gs('tab'), ['review', 'agent', 'reviewed', 'removed'], true) ? $gs('tab')
		: ($gs('removed') === '1' ? 'removed' : ($gs('reviewed') === '1' ? 'reviewed' : 'review'));   // old reviewed/removed params still work
	$show_removed = $tab === 'removed'; $show_rev = $tab === 'reviewed'; $show_agent = $tab === 'agent';
	$page = (ctype_digit($gs('page')) && (int)$gs('page') > 0) ? (int)$gs('page') : 1;
	$per = 25;

	$cols = [   // key => [label, order-by]
		'date' => ['Date', 'c.start_stamp'], 'agent' => ['Agent', 'lower(e.agent_name), c.agent_extension'], 'score' => ['Score', 's.total_score'], 'grade' => ['Grade', 's.total_score'],
		'dur' => ['Duration', 'c.duration_s'], 'sent' => ['Customer', 'q.customer_overall'], 'res' => ['Resolved', 'i.resolved'], 'topic' => ['Topic', 'lower(i.topic)'],
	];
	$sort = isset($cols[$gs('sort')]) ? $gs('sort') : 'date';
	$dir = $gs('dir') === 'asc' ? 'asc' : 'desc';

	$grade_sql = "case when round(s.total_score, 1) >= 90 then 'A' when round(s.total_score, 1) >= 80 then 'B' when round(s.total_score, 1) >= 70 then 'C' when round(s.total_score, 1) >= 60 then 'D' else 'F' end";
	$sql = " from v_pbx_ci_calls c
		join lateral (select uuid, total_score, reviewed_at, reviewed_by from v_pbx_ci_scores where call_uuid = c.uuid order by insert_date desc limit 1) s on true
		left join lateral (select effective_caller_id_name agent_name from v_extensions where domain_uuid = c.domain_uuid and extension = c.agent_extension limit 1) e on true
		left join v_pbx_ci_insights i on i.call_uuid = c.uuid
		left join v_pbx_ci_sentiment_q q on q.call_uuid = c.uuid
		where c.domain_uuid = :d and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$p = ['d' => $domain_uuid];
	if ($show_removed) $sql .= " and c.review_removed_at is not null";
	else $sql .= " and c.review_removed_at is null";
	if ($show_rev) $sql .= " and s.reviewed_at is not null";
	elseif ($show_agent) $sql .= " and c.agent_review_at is not null";
	elseif (!$show_removed) $sql .= " and s.reviewed_at is null and c.agent_review_at is null";
	if ($q !== '') {
		$like = '%' . addcslashes($q, '%_\\') . '%';
		$sql .= " and (coalesce(e.agent_name, '') ilike :q1 or coalesce(c.agent_extension, '') ilike :q2 or coalesce(i.topic, '') ilike :q3 or coalesce(i.summary, '') ilike :q4)";
		$p['q1'] = $p['q2'] = $p['q3'] = $p['q4'] = $like;
	}
	if ($from !== '') { $sql .= " and c.start_stamp >= cast(:from as date)"; $p['from'] = $from; }
	if ($to !== '') { $sql .= " and c.start_stamp < cast(:to as date) + 1"; $p['to'] = $to; }
	if ($agent !== '') { $sql .= " and c.agent_extension = :agent"; $p['agent'] = $agent; }
	if ($grade !== '') { $sql .= " and s.total_score is not null and ($grade_sql) = :grade"; $p['grade'] = $grade; }
	if ($resolved !== '') { $sql .= " and i.resolved = :res"; $p['res'] = $resolved; }
	if ($cat !== '') { $sql .= " and exists (select 1 from v_pbx_ci_call_categories cx where cx.call_uuid = c.uuid and cx.name = :cat)"; $p['cat'] = $cat; }
	if ($topicf !== '') { $sql .= " and lower(trim(i.topic)) = lower(trim(cast(:topic as text)))"; $p['topic'] = $topicf; }
	if ($sentf === 'pos') $sql .= " and q.customer_overall >= " . CI_SENT_T;
	if ($sentf === 'neg') $sql .= " and q.customer_overall <= " . -CI_SENT_T;
	if ($sentf === 'neu') $sql .= " and q.customer_overall > " . -CI_SENT_T . " and q.customer_overall < " . CI_SENT_T;
	//needs-attention toggles (each one narrows the list)
	if ($below !== null) { $sql .= " and s.total_score < :below"; $p['below'] = $below; }
	if ($t_unres) $sql .= " and i.resolved = 'no'";
	if ($t_neg) $sql .= " and q.customer_overall <= " . -CI_SENT_T;
	if ($t_emp) $sql .= " and exists (select 1 from v_pbx_ci_score_items si where si.score_uuid = s.uuid and si.item_key = 'understanding' and si.applicable and si.answer <= 2)";
	if ($t_alert) $sql .= " and exists (select 1 from v_pbx_ci_alerts al where al.call_uuid = c.uuid and al.state in ('new', 'ack'))";

	$total = (int)$database->select("select count(*)" . $sql, $p, 'column');
	$pages = max(1, (int)ceil($total / $per));
	if ($page > $pages) $page = $pages;
	$order = implode(', ', array_map(function ($x) use ($dir) { return trim($x) . ' ' . $dir . ' nulls last'; }, explode(',', $cols[$sort][1])));
	$rows = $database->select("select c.uuid, c.start_stamp, c.duration_s, c.agent_extension, e.agent_name, s.uuid score_uuid, s.total_score, s.reviewed_at, s.reviewed_by, c.review_removed_at, c.review_removed_by, c.agent_review_at, c.agent_review_by,
			($grade_sql) g, i.topic, i.resolved, q.customer_overall, q.trend,
			exists (select 1 from v_pbx_ci_score_items si where si.score_uuid = s.uuid and si.item_key = 'understanding' and si.applicable and si.answer <= 2) low_emp,
			exists (select 1 from v_pbx_ci_alerts al where al.call_uuid = c.uuid and al.state in ('new', 'ack')) open_alert"
		. $sql . " order by $order, c.start_stamp desc limit $per offset " . (($page - 1) * $per), $p, 'all');
	if (!is_array($rows)) $rows = [];

	$base = ['q' => $q, 'from' => $from, 'to' => $to, 'agent' => $agent, 'grade' => $grade, 'resolved' => $resolved, 'sent' => $sentf, 'cat' => $cat, 'topic' => $topicf,
		'below' => $below, 'unres' => $t_unres ? '1' : '', 'neg' => $t_neg ? '1' : '', 'emp' => $t_emp ? '1' : '', 'alert' => $t_alert ? '1' : '', 'tab' => $tab === 'review' ? '' : $tab];
	$qparams = function ($over = []) use ($base, $sort, $dir) {
		$a = array_merge($base, ['sort' => $sort, 'dir' => $dir], $over);
		return array_filter($a, function ($v) { return $v !== '' && $v !== null; });
	};
	$qs = function ($over = []) use ($qparams) { return 'review.php?' . http_build_query($qparams($over)); };

	$agents = $database->select("select c.agent_extension ext, max(e.effective_caller_id_name) nm from v_pbx_ci_calls c
		left join v_extensions e on e.domain_uuid = c.domain_uuid and e.extension = c.agent_extension
		where c.domain_uuid = :d and c.agent_extension is not null group by 1 order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($agents)) $agents = [];
	$catnames = $database->select("select distinct name from v_pbx_ci_call_categories where domain_uuid = :d order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($catnames)) $catnames = [];

	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$document['title'] = 'Call Intelligence - review';
	require_once "resources/header.php";
	$opt = function ($v, $label, $cur) { return '<option value="' . pci_h($v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . pci_h($label) . '</option>'; };
	$count_note = $show_removed ? ' removed from review' : ($show_rev ? ' reviewed' : ($show_agent ? ' needing agent review' : ' to review'));
	echo pci_page_open('review.php', 'Review', '<span>' . pci_h($total) . ' call' . ($total === 1 ? '' : 's') . $count_note . '</span>');
	echo '<div class="ci-subtabs">';
	foreach (['review' => 'To review', 'agent' => 'Needs Agent Review', 'reviewed' => 'Reviewed', 'removed' => 'Removed'] as $tk => $tl)
		echo '<a href="' . pci_h($qs(['tab' => $tk === 'review' ? '' : $tk, 'page' => ''])) . '"' . ($tab === $tk ? ' class="ci-active" aria-current="page"' : '') . '>' . pci_h($tl) . '</a>';
	echo '</div>';

	ob_start(); ?>
<form method="get" class="ci-filters">
	<label class="ci-field ci-f-wide"><span>Search (agent, topic, summary)</span><input class="ci-input" type="search" name="q" value="<?php echo pci_h($q); ?>" placeholder="Search calls"></label>
	<label class="ci-field"><span>From</span><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></label>
	<label class="ci-field"><span>To</span><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></label>
	<label class="ci-field"><span>Agent</span><select class="ci-select" name="agent"><?php echo $opt('', 'All agents', $agent);
		foreach ($agents as $a) echo $opt($a['ext'], trim((string)$a['nm']) !== '' ? $a['nm'] . ' (' . $a['ext'] . ')' : $a['ext'], $agent); ?></select></label>
	<label class="ci-field"><span>Grade</span><select class="ci-select" name="grade"><?php echo $opt('', 'Any grade', $grade); foreach (['A', 'B', 'C', 'D', 'F'] as $g) echo $opt($g, $g, $grade); ?></select></label>
	<label class="ci-field"><span>Resolved</span><select class="ci-select" name="resolved"><?php echo $opt('', 'Any', $resolved) . $opt('yes', 'Yes', $resolved) . $opt('no', 'No', $resolved) . $opt('unclear', 'Unclear', $resolved); ?></select></label>
	<label class="ci-field"><span>Customer sentiment</span><select class="ci-select" name="sent"><?php echo $opt('', 'Any', $sentf) . $opt('pos', 'Positive', $sentf) . $opt('neu', 'Neutral', $sentf) . $opt('neg', 'Negative', $sentf); ?></select></label>
	<label class="ci-field"><span>Category</span><select class="ci-select" name="cat"><?php echo $opt('', 'Any category', $cat); foreach ($catnames as $c) echo $opt($c['name'], $c['name'], $cat); ?></select></label>
	<label class="ci-field"><span>Topic (exact)</span><input class="ci-input" type="text" name="topic" value="<?php echo pci_h($topicf); ?>" placeholder="any topic"></label>
	<label class="ci-field"><span>Score below</span><input class="ci-input" type="text" name="below" value="<?php echo pci_h($below ?? ''); ?>" placeholder="e.g. 70" size="6"></label>
	<div class="ci-toggles"><span class="ci-muted">Needs attention:</span>
		<label class="ci-toggle"><input type="checkbox" name="unres" value="1"<?php echo $t_unres ? ' checked' : ''; ?>> Unresolved</label>
		<label class="ci-toggle"><input type="checkbox" name="neg" value="1"<?php echo $t_neg ? ' checked' : ''; ?>> Negative customer</label>
		<label class="ci-toggle"><input type="checkbox" name="emp" value="1"<?php echo $t_emp ? ' checked' : ''; ?>> Understanding 2 or lower</label>
		<label class="ci-toggle"><input type="checkbox" name="alert" value="1"<?php echo $t_alert ? ' checked' : ''; ?>> Has open alert</label>
		</div>
	<input type="hidden" name="tab" value="<?php echo pci_h($tab); ?>">
	<input type="hidden" name="sort" value="<?php echo pci_h($sort); ?>"><input type="hidden" name="dir" value="<?php echo pci_h($dir); ?>">
	<div class="ci-actions"><input type="submit" class="ci-btn ci-btn-primary" value="Filter"><a class="ci-btn" href="review.php">Clear</a></div>
</form>
<?php
	echo pci_card('Filters', ob_get_clean(), 'ci-c12');
	echo '<div class="ci-gap"></div>';

	$thead = function ($k, $extra = '') use ($cols, $sort, $dir, $qs) {
		$c = $cols[$k];
		$nd = ($sort === $k && $dir === 'asc') ? 'desc' : ($sort === $k ? 'asc' : ($k === 'date' ? 'desc' : 'asc'));
		$arrow = $sort === $k ? ($dir === 'asc' ? ' &#9650;' : ' &#9660;') : '';
		return '<th class="' . trim($extra . ($sort === $k ? ' ci-sorted' : '')) . '"' . ($sort === $k ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '')
			. '><a href="' . pci_h($qs(['sort' => $k, 'dir' => $nd, 'page' => 1])) . '">' . pci_h($c[0]) . $arrow . '</a></th>';
	};

	ob_start(); ?>
<form method="post" action="review.php">
<?php if ($can_review && $show_removed) { ?>
<div class="ci-bulkbar"><input type="submit" name="restore_selected" value="Restore selected" class="ci-btn ci-btn-sm ci-bulkbtn" disabled>
	<span class="ci-muted ci-small" id="ci-selcount">Nothing selected</span></div>
<?php } elseif ($can_review) { ?>
<div class="ci-bulkbar"><?php if (!$show_rev) { ?><input type="submit" name="mark_selected" value="Mark selected reviewed" class="ci-btn ci-btn-primary ci-btn-sm ci-bulkbtn" disabled>
	<?php } if ($show_agent) { ?><input type="submit" name="clear_agent_selected" value="Clear agent review" class="ci-btn ci-btn-sm ci-bulkbtn" disabled>
	<?php } elseif (!$show_rev) { ?><input type="submit" name="agent_review_selected" value="Needs Agent Review" class="ci-btn ci-btn-sm ci-bulkbtn" disabled>
	<?php } ?>
	<input type="submit" name="remove_selected" value="Remove selected" class="ci-btn ci-btn-sm ci-bulkbtn" disabled onclick="return confirm('Remove the selected calls from the Review list? Calls, recordings, transcripts and scores are kept.');">
	<span class="ci-muted ci-small" id="ci-selcount">Nothing selected</span></div>
<?php } ?>
<div class="ci-tablewrap"><table class="ci-table" id="ci-review">
<thead><tr>
<?php if ($can_review) echo '<th><input type="checkbox" id="ci-all" aria-label="Select all calls on this page"></th>'; ?>
<th>Call</th><?php echo $thead('date') . $thead('agent') . $thead('score', 'ci-num') . $thead('grade') . $thead('dur', 'ci-num') . $thead('topic') . $thead('sent') . $thead('res'); ?><th>Flags</th><?php echo $show_removed ? '<th>Removed</th>' : '<th>Reviewed</th>'; ?><?php if ($can_review) echo '<th></th>'; ?>
</tr></thead><tbody>
<?php foreach ($rows as $r) {
	$ext = trim((string)$r['agent_extension']); $suffix = $ext !== '' ? ' (' . $ext . ')' : '';
	$who = trim((string)$r['agent_name']) !== '' ? $r['agent_name'] . $suffix : ($ext !== '' ? $ext : 'Agent');
	$flags = '';
	if ($r['resolved'] === 'no') $flags .= pci_tag('Unresolved', '', 'The model judged the call not resolved');
	if ($r['customer_overall'] !== null && (float)$r['customer_overall'] <= -CI_SENT_T) $flags .= pci_tag('Negative customer');
	if ($r['low_emp'] === true || $r['low_emp'] === 't') $flags .= pci_tag('Low understanding', '', 'Understanding answer 2 or lower');
	if ($r['open_alert'] === true || $r['open_alert'] === 't') $flags .= pci_tag('Open alert');
	if ($r['total_score'] !== null && $below !== null && (float)$r['total_score'] < $below) $flags .= pci_tag('Score below ' . svg_n($below, 1));
	if ($r['total_score'] === null) $flags .= pci_tag('Not scored');
	$flagged = $r['agent_review_at'] !== null && $r['agent_review_at'] !== '';
	if ($flagged) $flags .= pci_tag('Needs agent review', 'ci-tag-alert', 'Flagged by ' . trim((string)$r['agent_review_by']) . ' ' . substr((string)$r['agent_review_at'], 0, 16));
	$reviewed = $r['reviewed_at'] !== null && $r['reviewed_at'] !== ''; ?>
<tr>
<?php if ($can_review) echo '<td>' . (($show_removed || $show_agent || !$reviewed) ? '<input type="checkbox" name="calls[]" class="ci-pick" value="' . pci_h($r['uuid']) . '" aria-label="Select call">' : '') . '</td>'; ?>
	<td><a href="call.php?id=<?php echo pci_h(urlencode($r['uuid'])); ?>">Open</a></td>
	<td class="ci-nw"><?php echo pci_h(substr((string)$r['start_stamp'], 0, 16)); ?></td>
	<td><?php echo pci_h($who); ?></td>
	<td class="ci-num"><?php echo $r['total_score'] === null ? '<span class="ci-muted">&ndash;</span>' : pci_h(svg_n($r['total_score'], 1)); ?></td>
	<td><?php echo $r['total_score'] === null ? '<span class="ci-muted">&ndash;</span>' : pci_grade_badge($r['g']); ?></td>
	<td class="ci-num"><?php echo pci_h(pci_fmt_time($r['duration_s'])); ?></td>
	<td><?php echo pci_h($r['topic']); ?></td>
	<td><?php echo ci_sent_html($r['customer_overall'], $r['trend'], false); ?></td>
	<td><?php echo in_array($r['resolved'], ['yes', 'no', 'unclear'], true) ? '<span class="ci-res ci-res-' . pci_h($r['resolved']) . '">' . pci_h(ucfirst($r['resolved'])) . '</span>' : '<span class="ci-muted">&ndash;</span>'; ?></td>
	<td><?php echo $flags; ?></td>
	<td class="ci-nw"><?php if ($show_removed) echo '<span title="' . pci_h($r['review_removed_at']) . '">Removed by ' . pci_h($r['review_removed_by']) . ' ' . pci_h(substr((string)$r['review_removed_at'], 0, 10)) . '</span>'; else echo $reviewed ? '<span title="' . pci_h($r['reviewed_at']) . '">' . pci_h($r['reviewed_by']) . ' ' . pci_h(substr((string)$r['reviewed_at'], 0, 10)) . '</span>' : '<span class="ci-muted">not yet</span>'; ?></td>
<?php if ($can_review) { ?>
<td class="ci-nw"><?php
	if ($show_removed) {
		echo '<button type="submit" name="restore_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm">Restore</button>';
	} else {
		if (!$reviewed || $flagged) echo '<button type="submit" name="mark_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm">Mark reviewed</button> ';
		if ($flagged) echo '<button type="submit" name="clear_agent_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm">Clear agent review</button> ';
		elseif (!$reviewed) echo '<button type="submit" name="agent_review_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm">Needs Agent Review</button> ';
		echo '<button type="submit" name="remove_one" value="' . pci_h($r['uuid']) . '" class="ci-btn ci-btn-sm" onclick="return confirm(\'Remove this call from the Review list? The call, recording, transcript and score are kept.\');">Remove</button>';
	}
?></td>
<?php } ?>
</tr>
<?php } if (!$rows) echo '<tr><td colspan="13" class="ci-empty">' . ($show_removed ? 'No removed calls match.' : ($show_rev ? 'No reviewed calls match.' : ($show_agent ? 'No calls flagged for agent review.' : 'Nothing left to review for these filters.'))) . '</td></tr>'; ?>
</tbody></table></div>
<?php if ($can_review) { ?>
<input type="hidden" name="qs" value="<?php echo pci_h(http_build_query($qparams(['page' => $page > 1 ? $page : '']))); ?>">
<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
<?php } ?>
</form>
<div class="ci-pager">
<?php if ($page > 1) echo '<a href="' . pci_h($qs(['page' => $page - 1])) . '">&laquo; Prev</a>'; ?>
<span>Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?> (<?php echo (int)$total; ?> calls)</span>
<?php if ($page < $pages) echo '<a href="' . pci_h($qs(['page' => $page + 1])) . '">Next &raquo;</a>'; ?>
</div>
<?php
	echo pci_card('Calls to review', ob_get_clean(), 'ci-c12 ci-flat');
	echo '<p class="ci-muted ci-small">Lists done, external calls of at least 60 seconds. Marking a call reviewed stamps the latest score with your name and the time and writes an audit entry; it does not change the score. Removing a call takes it out of the Review list without deleting the call, recording, transcript or score; restore it from the Removed tab. Needs Agent Review flags a call for a closer look at who the agent was; marking it reviewed clears the flag.'
		. ($can_review ? '' : ' You do not have permission to manage reviews.') . '</p>';
	echo pci_page_close();
?>
<script>
(function () {
	var all = document.getElementById('ci-all'), bulks = document.querySelectorAll('.ci-bulkbtn'), cnt = document.getElementById('ci-selcount');
	var picks = document.querySelectorAll('input.ci-pick');
	function upd() {
		var n = 0; for (var i = 0; i < picks.length; i++) if (picks[i].checked) n++;
		for (var b = 0; b < bulks.length; b++) bulks[b].disabled = n === 0;
		if (cnt) cnt.textContent = n === 0 ? 'Nothing selected' : n + ' selected';
		if (all) all.checked = n > 0 && n === picks.length;
	}
	if (all) all.addEventListener('change', function () { for (var i = 0; i < picks.length; i++) picks[i].checked = all.checked; upd(); });
	for (var i = 0; i < picks.length; i++) picks[i].addEventListener('change', upd);
	upd();
})();
</script>
<?php require_once "resources/footer.php"; ?>
