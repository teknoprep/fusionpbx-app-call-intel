<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/report_agents.php";
	require_once __DIR__ . "/resources/word_labels.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$own_domain = $_SESSION['domain_uuid'];
	$domain_uuid = $own_domain;
	if (permission_exists('domain_all') && isset($_GET['domain']) && is_string($_GET['domain']) && pci_is_uuid($_GET['domain'])) {
		$n = $database->select("select count(*) from v_pbx_ci_settings where domain_uuid = :d", ['d' => $_GET['domain']], 'column');
		if ((int)$n > 0) $domain_uuid = strtolower($_GET['domain']);
	}

	$ok = function ($v) { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); };
	$to = (isset($_GET['to']) && $ok($_GET['to'])) ? $_GET['to'] : date('Y-m-d');
	$from = (isset($_GET['from']) && $ok($_GET['from'])) ? $_GET['from'] : date('Y-m-d', strtotime('-29 days'));
	if ($from > $to) { $x = $from; $from = $to; $to = $x; }

	$agent_state = pci_report_agent_state($database, $domain_uuid);
	$base_q = ['from' => $from, 'to' => $to];
	if ($domain_uuid !== $own_domain) $base_q['domain'] = $domain_uuid;
	if ($agent_state['filter']) $base_q['agents'] = $agent_state['param'];
	$back = 'word_score.php?' . http_build_query($base_q);
	$url = function ($extra = []) use ($base_q) { return 'word_score_report.php?' . http_build_query(array_merge($base_q, $extra)); };

	$rid = (isset($_GET['rule']) && is_string($_GET['rule']) && pci_is_uuid($_GET['rule'])) ? strtolower($_GET['rule']) : '';
	$used = (isset($_GET['used']) && is_string($_GET['used']) && in_array($_GET['used'], ['0', '1'], true)) ? (int)$_GET['used'] : null;
	$page = (isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page']) && (int)$_GET['page'] > 0) ? min((int)$_GET['page'], 100000) : 1;
	$per = 25;

	$rule = ($rid !== '') ? $database->select("select uuid, name, short_label, phrases, scope, used_points, weight, enabled from v_pbx_ci_word_rules where uuid = :r and domain_uuid = :d", ['r' => $rid, 'd' => $domain_uuid], 'row') : null;
	$sid = $rule ? pci_word_rule_short_id($rule) : '';
	$fullname = $rule ? (string)$rule['name'] : '';
	$pool_where = " c.domain_uuid = :d and c.start_stamp >= cast(:f as date) and c.start_stamp < cast(:t as date) + 1 and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$pool_p = ['d' => $domain_uuid, 'f' => $from, 't' => $to];
	$pool_where .= pci_report_agent_sql_filter($agent_state, $pool_p, 'c.agent_extension', 'ag');
	$pool = (int)$database->select("select count(*) from v_pbx_ci_calls c where" . $pool_where, $pool_p, 'column');

	$total = 0; $pages = 1; $rows = [];
	if ($rule && $used !== null) {
		$dp = array_merge($pool_p, ['r' => $rule['uuid'], 'u' => $used ? 'true' : 'false']);
		$cond = " w.rule_uuid = :r and w.domain_uuid = :d and w.applicable and w.used = cast(:u as boolean) and" . $pool_where;
		$total = (int)$database->select("select count(*) from v_pbx_ci_word_results w join v_pbx_ci_calls c on c.uuid = w.call_uuid where" . $cond, $dp, 'column');
		$pages = max(1, (int)ceil($total / $per));
		if ($page > $pages) $page = $pages;
		$rows = $database->select("select c.uuid, c.start_stamp, c.agent_extension, c.direction, w.used, w.hit_count, w.hits, w.points,
				s.total_score, s.grade, s.reviewed_at, s.reviewed_by, c.review_removed_at, c.review_removed_by, e.agent_name, tl.agent_label
			from v_pbx_ci_word_results w join v_pbx_ci_calls c on c.uuid = w.call_uuid
			left join lateral (select total_score, grade, reviewed_at, reviewed_by from v_pbx_ci_scores where call_uuid = c.uuid order by insert_date desc limit 1) s on true
			left join lateral (select effective_caller_id_name agent_name from v_extensions where domain_uuid = c.domain_uuid and extension = c.agent_extension limit 1) e on true
			left join lateral (select agent_label from v_pbx_ci_transcripts where call_uuid = c.uuid order by insert_date desc limit 1) tl on true
			where" . $cond . " order by (case when s.reviewed_at is not null or c.review_removed_at is not null then 1 else 0 end) asc, c.start_stamp desc, c.uuid limit " . (int)$per . " offset " . (int)(($page - 1) * $per), $dp, 'all');
		if (!is_array($rows)) $rows = [];
	}

	$document['title'] = 'Call Intelligence - word score report';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('data_mining_reports.php', 'Data Mining', 'Word Score'); ?>
<?php echo pci_dm_nav('word_score.php'); ?>
<div class="ci-grid" style="margin-bottom:12px"><div class="ci-c12" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
	<a class="ci-btn ci-btn-sm" href="<?php echo pci_h($back); ?>">&larr; Return</a>
	<form method="get" style="display:flex;gap:8px;align-items:end;margin:0">
		<input type="hidden" name="from" value="<?php echo pci_h($from); ?>"><input type="hidden" name="to" value="<?php echo pci_h($to); ?>">
		<?php if ($domain_uuid !== $own_domain) echo '<input type="hidden" name="domain" value="' . pci_h($domain_uuid) . '">'; ?>
		<?php if ($rid !== '') echo '<input type="hidden" name="rule" value="' . pci_h($rid) . '">'; ?>
		<?php if ($used !== null) echo '<input type="hidden" name="used" value="' . (int)$used . '">'; ?>
		<?php echo pci_report_agent_dropdown($agent_state); ?>
		<button type="submit" class="ci-btn ci-btn-sm">Apply</button>
	</form>
	<span class="ci-muted ci-small"><?php echo pci_h($from); ?> to <?php echo pci_h($to); ?> · <?php echo (int)$pool; ?> eligible calls in pool</span>
</div></div>
<?php
	if (!$rule) {
		echo '<div class="ci-grid">' . pci_card('Rule not found', '<p class="ci-muted">This word rule does not exist for this domain. <a href="' . pci_h($back) . '">Return to Word Score</a>.</p>') . '</div>';
	} elseif ($used === null) {
		echo '<div class="ci-grid">' . pci_card($sid, '<p class="ci-muted ci-small">Short ID: <b title="' . pci_h($fullname) . '">' . pci_h($sid) . '</b> &mdash; ' . pci_h($fullname) . '</p><p class="ci-muted">No used / not used state was chosen. <a href="' . pci_h($back) . '">Return to Word Score</a>.</p>') . '</div>';
	} else {
		$pager = '<div class="ci-pager"><span>Page ' . (int)$page . ' of ' . (int)$pages . ' (' . (int)$total . ' calls)</span>';
		if ($page > 1) $pager .= '<a href="' . pci_h($url(['rule' => $rule['uuid'], 'used' => $used, 'page' => $page - 1])) . '">&laquo; Prev</a>';
		if ($page < $pages) $pager .= '<a href="' . pci_h($url(['rule' => $rule['uuid'], 'used' => $used, 'page' => $page + 1])) . '">Next &raquo;</a>';
		$pager .= '</div>';
		ob_start();
		echo '<p class="ci-muted ci-small">Short ID: <b title="' . pci_h($fullname) . '">' . pci_h($sid) . '</b> &mdash; ' . pci_h($fullname) . '</p>';
		echo '<p class="ci-muted">' . ($used ? 'Used' : 'Not used') . ' · ' . (int)$total . ' calls' . ($pool > 0 ? ' (' . number_format(100 * $total / $pool, 1) . '% of the pool)' : '')
			. '. Reviewed or removed calls stay visible, greyed out, and are sorted to the bottom.</p>';
		echo $pager;
		echo '<div class="ci-tablewrap"><table class="ci-table"><thead><tr><th>Start</th><th>Agent</th><th>Score</th><th>Word rule</th><th>Hits / evidence</th><th>Review</th></tr></thead><tbody>';
		foreach ($rows as $r) {
			$ext = trim((string)$r['agent_extension']); $suffix = $ext !== '' ? ' (' . $ext . ')' : '';
			$label = trim((string)$r['agent_label']); $name = trim((string)$r['agent_name']);
			$who = $name !== '' ? $name . $suffix : (($label !== '' && $label !== 'Agent') ? $label . $suffix : ($ext !== '' ? $ext : 'Agent'));
			$hits = json_decode((string)$r['hits'], true);
			$ev = '';
			if (!$used) $ev = '<span class="ci-muted">Not used</span>';
			elseif (is_array($hits) && $hits) {
				$ev = '<div class="ci-hits">';
				foreach (array_slice($hits, 0, 3) as $h) {
					if (!is_array($h)) continue;
					$ev .= '<div><b>' . pci_h($h['phrase'] ?? '') . '</b> <a href="call.php?id=' . pci_h(urlencode($r['uuid'])) . '" title="Open the call">' . pci_h(pci_fmt_time($h['t'] ?? 0)) . '</a> &ldquo;' . pci_h(mb_strimwidth((string)($h['quote'] ?? ''), 0, 120, '…')) . '&rdquo;</div>';
				}
				if ((int)$r['hit_count'] > 3) $ev .= '<div class="ci-muted">+ ' . ((int)$r['hit_count'] - 3) . ' more</div>';
				$ev .= '</div>';
			}
			$score = $r['total_score'] === null ? '<span class="ci-muted">&ndash;</span>' : pci_grade_badge($r['grade'] ?: '') . ' <span class="ci-muted">' . pci_h(number_format((float)$r['total_score'], 1)) . '</span>';
			$reviewed = !empty($r['reviewed_at']); $removed = !empty($r['review_removed_at']); $seen = $reviewed || $removed;
			$state = $removed
				? pci_tag('Removed', '', 'Removed by ' . (string)$r['review_removed_by'] . ' on ' . substr((string)$r['review_removed_at'], 0, 10))
				: ($reviewed ? pci_tag('Reviewed', '', 'Reviewed by ' . (string)$r['reviewed_by'] . ' on ' . substr((string)$r['reviewed_at'], 0, 10)) : '<span class="ci-muted">To review</span>');
			echo '<tr' . ($seen ? ' class="ci-dm-seen"' : '') . '><td class="ci-nw"><a href="call.php?id=' . pci_h(urlencode($r['uuid'])) . '">' . pci_h(substr((string)$r['start_stamp'], 0, 16)) . '</a></td>'
				. '<td>' . pci_h($who) . '</td><td class="ci-nw">' . $score . '</td>'
				. '<td>' . ($used ? 'Used' : 'Not used') . ' <span class="ci-muted">(' . pci_h(number_format((float)$r['points'], 1)) . ' pts)</span></td>'
				. '<td>' . $ev . '</td><td class="ci-nw">' . $state . '</td></tr>';
		}
		if (!$rows) echo '<tr><td colspan="6" class="ci-empty">No calls in this state in this date range.</td></tr>';
		echo '</tbody></table></div>' . $pager;
		echo pci_card($sid, ob_get_clean(), 'ci-c12 ci-flat');
	}
	echo pci_page_close();
	require_once "resources/footer.php";
?>
