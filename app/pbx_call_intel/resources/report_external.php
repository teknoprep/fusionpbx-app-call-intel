<?php
	// External party (not the agent, not the office) for report call lists: number from the CDR, name from AI speaker detection.
	// Inbound: the caller. Outbound: the dialled number. Name: first named customer-side speaker on the call (earliest first_ts).

	function pci_fmt_phone($n) {
		$n = trim((string)$n);
		if (preg_match('/^\+?\d{7,}$/', $n) !== 1) return '';   // park slots, extensions, feature codes are not outside numbers
		$d = preg_replace('/\D/', '', $n);
		if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
		if (strlen($d) === 10) return '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6);
		return trim((string)$n);
	}

	/** [call_uuid => ['number' => formatted, 'name' => string]] for up to a page of calls (bound parameters). */
	function pci_report_externals($database, $domain_uuid, array $call_uuids) {
		$ids = array_values(array_unique(array_filter($call_uuids, 'pci_is_uuid')));
		if (!$ids) return [];
		$p = ['d' => $domain_uuid]; $ph = [];
		foreach ($ids as $i => $id) { $ph[] = ':c' . $i; $p['c' . $i] = $id; }
		$rows = $database->select("select c.uuid, c.direction,
				case when c.direction = 'outbound' then coalesce(nullif(trim(x.caller_destination), ''), nullif(trim(x.destination_number), ''))
					else nullif(trim(x.caller_id_number), '') end num,
				sp.display_name nm
			from v_pbx_ci_calls c
			left join v_xml_cdr x on x.xml_cdr_uuid = c.xml_cdr_uuid
			left join lateral (select display_name from v_pbx_ci_call_speakers s where s.call_uuid = c.uuid and s.side = 'customer'
				and s.display_name is not null and btrim(s.display_name) <> '' order by s.first_ts asc nulls last, s.speaker_key limit 1) sp on true
			where c.domain_uuid = :d and c.uuid in (" . implode(', ', $ph) . ")", $p, 'all');
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $r) $out[strtolower((string)$r['uuid'])] = ['number' => (string)($r['num'] ?? '') !== '' ? pci_fmt_phone($r['num']) : '', 'name' => trim((string)($r['nm'] ?? ''))];
		return $out;
	}

	function pci_external_cell($ext, $call_uuid) {
		$e = $ext[strtolower((string)$call_uuid)] ?? ['number' => '', 'name' => ''];
		$h = '';
		if ($e['name'] !== '') $h .= '<div>' . pci_h($e['name']) . '</div>';
		if ($e['number'] !== '') $h .= '<div class="ci-muted ci-small ci-nw">' . pci_h($e['number']) . '</div>';
		return $h !== '' ? $h : '<span class="ci-muted">&ndash;</span>';
	}
?>
