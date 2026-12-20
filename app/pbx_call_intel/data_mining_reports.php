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

	$questions = $database->select("select uuid, question, answers from v_pbx_ci_dm_questions where domain_uuid = :d and enabled order by insert_date, uuid", ['d' => $domain_uuid], 'all');
	if (!is_array($questions)) $questions = [];
	$pool = (int)$database->select("select count(*) from v_pbx_ci_calls c where" . $pool_where, $pool_p, 'column');

	$document['title'] = 'Call Intelligence - data mining reports';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('data_mining_reports.php', 'Data Mining', 'Answers mined from calls'); ?>
<?php echo pci_dm_nav('data_mining_reports.php'); ?>
<form method="get" class="ci-grid" style="margin-bottom:16px"><section class="ci-card ci-c12"><div class="ci-card-b"><div class="ci-filters">
	<div><label>From</label><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></div>
	<div><label>To</label><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></div>
	<?php echo pci_report_agent_dropdown($agent_state); ?>
	<?php if ($domain_uuid !== $own_domain) echo '<input type="hidden" name="domain" value="' . pci_h($domain_uuid) . '">'; ?>
	<div class="ci-actions"><button type="submit" class="ci-btn ci-btn-primary">Apply</button></div>
</div><p class="ci-muted ci-small" style="margin:10px 0 0">Pool: <?php echo (int)$pool; ?> finished external calls of at least 60 seconds, <?php echo pci_h($from); ?> to <?php echo pci_h($to); ?>. Click any answer, count or share to open its calls on a separate page.</p></div></section></form>
<?php
	if (!$questions) {
		echo '<div class="ci-grid">' . pci_card('No data mining questions', '<p class="ci-muted">There are no enabled questions. Add some under <a href="data_mining.php">Questionnaire → Data Mining Questions</a>; reports build automatically once the worker has answered calls.</p>') . '</div>';
	} else {
		echo '<div class="ci-grid">';
		foreach ($questions as $q) {
			$allowed = json_decode((string)$q['answers'], true);
			if (!is_array($allowed)) $allowed = [];
			$rows = $database->select("select a.answer, count(*) n from v_pbx_ci_dm_answers a join v_pbx_ci_calls c on c.uuid = a.call_uuid
				where a.question_uuid = :q and a.domain_uuid = :d and" . $pool_where . " group by a.answer",
				array_merge($pool_p, ['q' => $q['uuid']]), 'all');
			$counts = [];
			foreach (is_array($rows) ? $rows : [] as $r) $counts[(string)$r['answer']] = (int)$r['n'];
			$answered = array_sum($counts);
			$labels = [];
			foreach ($allowed as $a) { $a = (string)$a; $labels[$a] = ['n' => $counts[$a] ?? 0, 'other' => false]; }
			foreach ($counts as $a => $n) { if (!isset($labels[$a])) $labels[$a] = ['n' => $n, 'other' => true]; }
			ob_start();
			echo '<p class="ci-muted">' . (int)$answered . ' of ' . (int)$pool . ' calls answered' . ($pool > 0 ? ' (' . number_format(100 * $answered / $pool, 1) . '%)' : '') . '</p>';
			echo '<div class="ci-tablewrap"><table class="ci-table"><thead><tr><th>Answer</th><th class="ci-num">Calls</th><th class="ci-num">Share</th><th style="width:40%"></th></tr></thead><tbody>';
			foreach ($labels as $a => $info) {
				$pct = $answered > 0 ? 100 * $info['n'] / $answered : 0;
				$link = 'data_mining_report.php?' . http_build_query(array_merge($base_q, ['question' => $q['uuid'], 'answer' => (string)$a]));
				echo '<tr><td><a href="' . pci_h($link) . '" title="Open these calls">' . pci_h($a === '' ? '(empty)' : $a) . '</a>' . ($info['other'] ? ' ' . pci_tag('stale / other', '', 'Not in the current allowed answers') : '') . '</td>'
					. '<td class="ci-num"><a href="' . pci_h($link) . '" title="Open these calls">' . (int)$info['n'] . '</a></td><td class="ci-num"><a href="' . pci_h($link) . '" title="Open these calls">' . number_format($pct, 1) . '%</a></td>'
					. '<td><div class="ci-bar"><i style="width:' . number_format(min(100, $pct), 1, '.', '') . '%;background:' . ($info['other'] ? '#9ba7b6' : '#0972d3') . '"></i></div></td></tr>';
			}
			echo '</tbody></table></div>';
			echo pci_card($q['question'], ob_get_clean(), 'ci-c12');
		}
		echo '</div>';
	}
	echo pci_page_close();
	require_once "resources/footer.php";
?>
