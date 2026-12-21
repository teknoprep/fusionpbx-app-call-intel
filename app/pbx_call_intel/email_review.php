<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_review = permission_exists('pbx_call_intel_review');
	$id = $_GET['id'] ?? '';
	if (!pci_is_uuid($id)) { echo "invalid id"; exit; }
	$call = $database->select("select * from v_pbx_ci_calls where uuid = :id and domain_uuid = :d", ['id' => $id, 'd' => $domain_uuid], 'row');
	if (empty($call)) { echo "not found"; exit; }

	$one = function ($sql) use ($database, $id) { $r = $database->select($sql, ['id' => $id], 'row'); return is_array($r) ? $r : []; };
	$tr = $one("select agent_label, agent_label_source, agent_person, agent_person_source, agent_person_confidence from v_pbx_ci_transcripts where call_uuid = :id order by insert_date desc limit 1");
	$score = $one("select * from v_pbx_ci_scores where call_uuid = :id order by insert_date desc limit 1");
	$ins = $one("select * from v_pbx_ci_insights where call_uuid = :id limit 1");
	$notes = $database->select("select note, author, insert_date from v_pbx_ci_call_notes where call_uuid = :id order by insert_date asc", ['id' => $id], 'all');
	if (!is_array($notes)) $notes = [];
	$items = $score ? $database->select("select * from v_pbx_ci_score_items where score_uuid = :s", ['s' => $score['uuid']], 'all') : [];
	if (!is_array($items)) $items = [];
	$is_internal = ($call['internal'] === true || $call['internal'] === 't');
	if (!$score || $is_internal) { echo "no review available for this call"; exit; }

	//agent display name (same rules as call.php)
	$agent_name = $database->select("select effective_caller_id_name from v_extensions where domain_uuid = :d and extension = :e limit 1", ['d' => $domain_uuid, 'e' => $call['agent_extension']], 'column');
	if (trim((string)$agent_name) === '') $agent_name = $database->select("select description from v_extensions where domain_uuid = :d and extension = :e limit 1", ['d' => $domain_uuid, 'e' => $call['agent_extension']], 'column');
	$ext = trim((string)$call['agent_extension']); $ext_suffix = $ext !== '' ? ' (' . $ext . ')' : '';
	$al_src = (string)($tr['agent_label_source'] ?? ''); $al_name = trim((string)($tr['agent_label'] ?? ''));
	$agent_label = trim((string)$agent_name) !== '' ? trim($agent_name) . $ext_suffix : ($ext !== '' ? $ext : 'Agent');
	if ($al_name !== '' && in_array($al_src, ['spoken_known', 'neutral'], true)) $agent_label = $al_name;
	elseif ($al_name !== '' && $al_src === 'extension' && trim((string)$agent_name) === '') $agent_label = $al_name . $ext_suffix;
	$ap_name = trim((string)($tr['agent_person'] ?? '')); $ap_src = (string)($tr['agent_person_source'] ?? '');
	$ap_conf = ($tr['agent_person_confidence'] ?? '') !== '' ? (float)$tr['agent_person_confidence'] : null;
	if ($ap_name !== '' && strpos($ap_src, 'ai_unknown') !== 0 && $ap_src !== 'ai_error' && $ap_conf !== null && $ap_conf >= 0.7) $agent_label = $ap_name . $ext_suffix;
	$date_txt = substr((string)$call['start_stamp'], 0, 16);
	$grade = $score['grade'] ?: svg_grade_for($score['total_score']);

	$word_names = pci_word_rule_names($database, $domain_uuid);
	$order = ['greeting', 'need', 'understanding', 'resolution', 'closing'];
	usort($items, function ($a, $b) use ($order) { $wa = strpos((string)$a['item_key'], 'word:') === 0; $wb = strpos((string)$b['item_key'], 'word:') === 0; if ($wa || $wb) return ($wa <=> $wb) ?: strcmp((string)$a['item_key'], (string)$b['item_key']); $x = array_search($a['item_key'], $order); $y = array_search($b['item_key'], $order); return ($x === false ? 99 : $x) <=> ($y === false ? 99 : $y); });
	$truthy = function ($v) { return $v === true || $v === 't' || $v === '1' || $v === 1; };
	$ans_text = function ($it) {
		if (strpos((string)($it['item_key'] ?? ''), 'word:') === 0) return ((float)($it['answer'] ?? 0)) >= 1 ? 'Used' : 'Not used';
		if ($it['answer'] === null || $it['answer'] === '') return 'n/a';
		$a = (float)$it['answer'];
		if ($a == 0) return 'No';
		if ($a == 1 && $it['points'] !== null && (float)$it['points'] >= 100) return 'Yes';
		return svg_n($a, 0) . ' / 5';
	};

	//review HTML: inline styles only, everything escaped; no audio, no transcript
	$build_html = function ($message) use ($agent_label, $date_txt, $call, $score, $grade, $items, $truthy, $ans_text, $word_names, $ins, $notes, $is_internal) {
		$ts = 'padding:6px 8px;border:1px solid #d5dbdb;text-align:left;vertical-align:top;font-size:13px';
		$h = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#16191f;line-height:1.5;max-width:720px">';
		foreach (preg_split('/\r\n|\r|\n/', trim((string)$message)) as $line) {
			$h .= trim($line) === '' ? '' : '<p style="margin:0 0 10px">' . pci_h($line) . '</p>';
		}
		$h .= '<hr style="border:0;border-top:1px solid #d5dbdb;margin:18px 0">';
		$h .= '<h2 style="font-size:18px;margin:0 0 10px">Independent call review</h2>';
		$h .= '<table style="border-collapse:collapse;margin:0 0 14px">';
		foreach ([['Agent', $agent_label], ['Date', $date_txt], ['Duration', pci_fmt_time($call['duration_s'])], ['Direction', ucfirst((string)$call['direction'])],
				['Score', $score['total_score'] === null ? 'n/a' : svg_n($score['total_score'], 1) . ' / 100' . ($grade !== '' ? ' (grade ' . $grade . ')' : '')]] as $kv)
			$h .= '<tr><td style="padding:2px 14px 2px 0;color:#5f6b7a">' . pci_h($kv[0]) . '</td><td style="padding:2px 0"><b>' . pci_h($kv[1]) . '</b></td></tr>';
		$h .= '</table>';
		if ($items) {
			$h .= '<h3 style="font-size:15px;margin:0 0 6px">Scorecard</h3><table style="border-collapse:collapse;width:100%"><tr>';
			foreach (['Item', 'Answer', 'Points', 'Weight', 'Evidence'] as $c) $h .= '<th style="' . $ts . ';background:#f2f3f3">' . pci_h($c) . '</th>';
			$h .= '</tr>';
			foreach ($items as $it) {
				$app = $truthy($it['applicable']) && $it['points'] !== null;
				$h .= '<tr><td style="' . $ts . '">' . pci_h(pci_item_label($it['item_key'], $word_names)) . '</td><td style="' . $ts . '">' . pci_h($app ? $ans_text($it) : 'N/A') . '</td>'
					. '<td style="' . $ts . '">' . pci_h($app ? svg_n($it['points'], 0) . ' / 100' : '-') . '</td><td style="' . $ts . '">' . pci_h(svg_n($it['weight'], 1)) . '</td>'
					. '<td style="' . $ts . '">' . (!empty($it['evidence']) ? '&ldquo;' . pci_h($it['evidence']) . '&rdquo;' : '') . '</td></tr>';
			}
			$h .= '</table>';
		}
		if (!empty($ins)) {
			$r = (string)($ins['resolved'] ?? '');
			$h .= '<h3 style="font-size:15px;margin:16px 0 6px">Summary</h3>';
			if (trim((string)($ins['summary'] ?? '')) !== '') $h .= '<p style="margin:0 0 8px">' . pci_h($ins['summary']) . '</p>';
			if (trim((string)($ins['topic'] ?? '')) !== '') $h .= '<p style="margin:0 0 4px"><span style="color:#5f6b7a">Topic:</span> ' . pci_h($ins['topic']) . '</p>';
			if (in_array($r, ['yes', 'no', 'unclear'], true)) $h .= '<p style="margin:0 0 4px"><span style="color:#5f6b7a">Resolved:</span> ' . pci_h(ucfirst($r)) . '</p>';
		}
		if ($notes) {
			$h .= '<h3 style="font-size:15px;margin:16px 0 6px">Reviewer notes</h3>';
			foreach ($notes as $n) $h .= '<p style="margin:0 0 8px;padding:6px 10px;border-left:3px solid #0972d3;background:#f8fafc">' . nl2br(pci_h($n['note'])) . '<br><span style="font-size:12px;color:#5f6b7a">' . pci_h($n['author']) . ', ' . pci_h(substr((string)$n['insert_date'], 0, 10)) . '</span></p>';
		}
		return $h . '</div>';
	};

	//form values
	$to_raw = ''; $subject = 'Independent call review - ' . $agent_label . ' - ' . substr($date_txt, 0, 10); $message = '';
	$self = 'email_review.php?id=' . urlencode($id);

	if (!empty($_POST['send_review'])) {
		$to_raw = trim((string)($_POST['to'] ?? '')); $subject = trim((string)($_POST['subject'] ?? '')); $message = trim((string)($_POST['message'] ?? ''));
		$token = new token;
		$err = '';
		$recips = [];
		if (!$can_review) $err = 'Not allowed to send reviews';
		elseif (!$token->validate($_SERVER['PHP_SELF'])) $err = 'Invalid token';
		else {
			foreach (preg_split('/[,;\s]+/', $to_raw, -1, PREG_SPLIT_NO_EMPTY) as $e) {
				if (!filter_var($e, FILTER_VALIDATE_EMAIL)) { $err = 'Invalid email address: ' . $e; break; }
				$recips[strtolower($e)] = $e;
			}
			if ($err === '' && !$recips) $err = 'Enter at least one recipient';
			elseif ($err === '' && count($recips) > 10) $err = 'At most 10 recipients';
			elseif ($err === '' && ($subject === '' || mb_strlen($subject) > 200)) $err = 'Subject is required (max 200 characters)';
			elseif ($err === '' && ($message === '' || mb_strlen($message) > 5000)) $err = 'Message is required (max 5000 characters)';
		}
		if ($err !== '') { message::add($err, 'negative'); }
		else {
			$ok = false;
			try {
				$email_settings = new settings(['database' => $database, 'domain_uuid' => $domain_uuid]);
				$email = new email(['domain_uuid' => $domain_uuid]);
				$email->recipients = implode(', ', array_values($recips));
				$email->subject = $subject;
				$email->body = $build_html($message);
				$email->from_address = (string)$email_settings->get('email', 'smtp_from', '');
				$email->from_name = (string)$email_settings->get('email', 'smtp_from_name', '');
				$res = $email->send(); $ok = ($res === true || $res === 'Added to queue');
				if (!$ok) { error_log('pbx_call_intel review_email failed: ' . (is_string($res) ? $res : json_encode($res)) . ' ' . (string)$email->error); }
			} catch (Throwable $ex) { error_log('pbx_call_intel review_email exception: ' . $ex->getMessage()); $ok = false; }
			pci_audit($database, $domain_uuid, 'review_email', 'v_pbx_ci_calls:' . $id, ['call' => $id, 'to' => array_values($recips), 'subject' => $subject, 'success' => $ok]);
			if ($ok) { message::add('Review email sent to ' . implode(', ', $recips)); header('Location: call.php?id=' . urlencode($id)); exit; }
			message::add('The email could not be sent. Check the FusionPBX email settings.', 'negative');
		}
	}

	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$document['title'] = 'Email review';
	require_once "resources/header.php";
	echo pci_page_open('calls.php', 'Email review', '<span><b>' . pci_h($agent_label) . '</b></span><span>' . pci_h($date_txt) . '</span><span><a href="call.php?id=' . pci_h(urlencode($id)) . '">&laquo; Back to call</a></span>');

	if ($can_review) {
		ob_start(); ?>
<form method="post" action="<?php echo pci_h($self); ?>" class="ci-emailform">
	<label class="ci-field"><span>To (up to 10 addresses, comma or semicolon separated)</span><input class="ci-input" type="text" name="to" value="<?php echo pci_h($to_raw); ?>" required></label>
	<label class="ci-field"><span>Subject</span><input class="ci-input" type="text" name="subject" maxlength="200" value="<?php echo pci_h($subject); ?>" required></label>
	<label class="ci-field"><span>Message (reviewer feedback; placed before the review)</span><textarea name="message" maxlength="5000" required><?php echo pci_h($message); ?></textarea></label>
	<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
	<div class="ci-actions"><input type="submit" name="send_review" value="Send review" class="ci-btn ci-btn-primary" onclick="return confirm('Send this review by email?');"></div>
</form>
<?php
		echo pci_card('Send review', ob_get_clean(), 'ci-c12');
	} else {
		echo pci_card('Send review', '<p class="ci-muted">You do not have permission to send reviews.</p>', 'ci-c12');
	}
	echo '<div class="ci-gap"></div>';
	echo pci_card('Preview', '<p class="ci-muted ci-small">Nothing is sent until you press Send review. Your message appears above the review. No audio or transcript is attached.</p><div class="ci-emailprev">'
		. $build_html($message !== '' ? $message : '[Your message appears here]') . '</div>', 'ci-c12');
	echo pci_page_close();
	require_once "resources/footer.php";
