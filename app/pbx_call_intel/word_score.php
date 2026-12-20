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
	$pool_where = " c.domain_uuid = :d and c.start_stamp >= cast(:f as date) and c.start_stamp < cast(:t as date) + 1 and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$pool_p = ['d' => $domain_uuid, 'f' => $from, 't' => $to];
	$pool_where .= pci_report_agent_sql_filter($agent_state, $pool_p, 'c.agent_extension', 'ag');

	$rules = $database->select("select uuid, name, short_label, phrases, scope, used_points, weight, enabled from v_pbx_ci_word_rules where domain_uuid = :d order by enabled desc, insert_date, uuid", ['d' => $domain_uuid], 'all');
	if (!is_array($rules)) $rules = [];
	$pool = (int)$database->select("select count(*) from v_pbx_ci_calls c where" . $pool_where, $pool_p, 'column');
	$stat_rows = $database->select("select w.rule_uuid, count(*) filter (where w.used) used_n, count(*) filter (where not w.used) not_n, avg(w.points) av
		from v_pbx_ci_word_results w join v_pbx_ci_calls c on c.uuid = w.call_uuid
		where w.domain_uuid = :d and w.applicable and" . $pool_where . " group by w.rule_uuid", $pool_p, 'all');
	$stats = [];
	foreach (is_array($stat_rows) ? $stat_rows : [] as $r) $stats[strtolower((string)$r['rule_uuid'])] = $r;
	$scope_label = ['agent' => 'Agent', 'customer' => 'Customer', 'both' => 'Both'];

	$document['title'] = 'Call Intelligence - word score';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('data_mining_reports.php', 'Data Mining', 'Word and phrase usage'); ?>
<?php echo pci_dm_nav('word_score.php'); ?>
<form method="get" class="ci-grid" style="margin-bottom:16px"><section class="ci-card ci-c12"><div class="ci-card-b"><div class="ci-filters">
	<div><label>From</label><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></div>
	<div><label>To</label><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></div>
	<?php echo pci_report_agent_dropdown($agent_state); ?>
	<?php if ($domain_uuid !== $own_domain) echo '<input type="hidden" name="domain" value="' . pci_h($domain_uuid) . '">'; ?>
	<div class="ci-actions"><button type="submit" class="ci-btn ci-btn-primary">Apply</button></div>
</div><p class="ci-muted ci-small" style="margin:10px 0 0">Pool: <?php echo (int)$pool; ?> finished external calls of at least 60 seconds, <?php echo pci_h($from); ?> to <?php echo pci_h($to); ?>. Click a count to open its calls. Rules are managed under <a href="word_usage.php">Questionnaire &rarr; Word usage</a>.</p></div></section></form>
<?php
	if (!$rules) {
		echo '<div class="ci-grid">' . pci_card('No word rules', '<p class="ci-muted">Word rules count how often agents or customers say chosen words and phrases, using the transcript only (no AI), and add the result to each call score. Add rules under <a href="word_usage.php">Questionnaire &rarr; Word usage</a>; results appear here once the worker has evaluated the calls.</p>') . '</div>';
	} else {
		$b = '<div class="ci-tablewrap"><table class="ci-table"><thead><tr><th>ID</th><th>Who</th><th class="ci-num">Score if used</th><th class="ci-num">Weight</th><th class="ci-num">Used</th><th class="ci-num">Not used</th><th class="ci-num">Share used</th><th class="ci-num">Avg points</th></tr></thead><tbody>';
		$legend = [];
		foreach ($rules as $r) {
			$sid = pci_word_rule_short_id($r);
			if (trim((string)$r['name']) !== $sid) $legend[] = $sid . ' = ' . (string)$r['name'];
			$s = $stats[strtolower((string)$r['uuid'])] ?? null;
			$un = $s ? (int)$s['used_n'] : 0; $nn = $s ? (int)$s['not_n'] : 0; $tot = $un + $nn;
			$en = ($r['enabled'] === true || $r['enabled'] === 't' || $r['enabled'] === '1');
			$lk = function ($u, $n) use ($base_q, $r) { return $n > 0 ? '<a href="' . pci_h('word_score_report.php?' . http_build_query(array_merge($base_q, ['rule' => $r['uuid'], 'used' => $u]))) . '" title="Open these calls">' . (int)$n . '</a>' : '0'; };
			$ph = json_decode((string)$r['phrases'], true);
			$ph = is_array($ph) ? implode(', ', array_map('strval', $ph)) : '';
			$b .= '<tr' . ($en ? '' : ' class="ci-dm-seen"') . '><td><b title="' . pci_h((string)$r['name']) . '">' . pci_h($sid) . '</b>' . ($en ? '' : ' ' . pci_tag('disabled')) . '<div class="ci-muted ci-small" title="' . pci_h($ph) . '">' . pci_h(mb_strimwidth($ph, 0, 90, '…')) . '</div></td>'
				. '<td>' . pci_h($scope_label[$r['scope']] ?? (string)$r['scope']) . '</td>'
				. '<td class="ci-num">' . pci_h(number_format((float)$r['used_points'], 1)) . '</td><td class="ci-num">' . pci_h(rtrim(rtrim(number_format((float)$r['weight'], 2, '.', ''), '0'), '.')) . '</td>'
				. '<td class="ci-num">' . $lk(1, $un) . '</td><td class="ci-num">' . $lk(0, $nn) . '</td>'
				. '<td class="ci-num">' . ($tot > 0 ? pci_h(number_format(100 * $un / $tot, 1)) . '%' : '&ndash;') . '</td>'
				. '<td class="ci-num">' . ($s && $tot > 0 ? pci_h(number_format((float)$s['av'], 1)) : '&ndash;') . '</td></tr>';
		}
		$b .= '</tbody></table></div><p class="ci-muted ci-small" style="margin:10px 0 0">Calls where the checked side never speaks are N/A and are not counted. Disabled rules keep no results for new calls.'
			. ($legend ? ' Short IDs: ' . pci_h(implode('; ', $legend)) . '.' : '') . '</p>';
		echo '<div class="ci-grid">' . pci_card('Word rules', $b, 'ci-c12') . '</div>';
	}
	echo pci_page_close();
	require_once "resources/footer.php";
?>
