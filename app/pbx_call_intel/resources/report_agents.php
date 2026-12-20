<?php
	// Shared multi-select agent filter for report pages.
	// Options are every extension identified on a call or score in the domain.
	// URL/request contract: agents=101,103 (subset), agents=none (none), omitted = all.
	// agents_form=1 lets a submitted form express "all checkboxes unchecked".

	function pci_report_agent_options($database, $domain_uuid) {
		$rows = $database->select("select a.ext, max(e.effective_caller_id_name) nm
			from (
				select agent_extension ext from v_pbx_ci_calls where domain_uuid = :d1 and agent_extension is not null and agent_extension <> ''
				union
				select agent_extension ext from v_pbx_ci_scores where domain_uuid = :d2 and agent_extension is not null and agent_extension <> ''
			) a
			left join v_extensions e on e.domain_uuid = :d3 and e.extension = a.ext
			group by a.ext", ['d1' => $domain_uuid, 'd2' => $domain_uuid, 'd3' => $domain_uuid], 'all');
		if (!is_array($rows)) $rows = [];
		$out = [];
		foreach ($rows as $r) {
			$ext = trim((string)($r['ext'] ?? ''));
			if ($ext === '') continue;
			$nm = trim((string)($r['nm'] ?? ''));
			$out[] = ['id' => $ext, 'name' => $nm, 'label' => $nm !== '' ? $nm . ' (' . $ext . ')' : 'ext ' . $ext];
		}
		usort($out, function ($a, $b) {
			$c = strcasecmp($a['name'] !== '' ? $a['name'] : $a['id'], $b['name'] !== '' ? $b['name'] : $b['id']);
			return $c !== 0 ? $c : strcmp($a['id'], $b['id']);
		});
		return $out;
	}

	function pci_report_agent_state($database, $domain_uuid) {
		$opts = pci_report_agent_options($database, $domain_uuid);
		$ids = [];
		$labels = [];
		foreach ($opts as $o) { $ids[] = (string)$o['id']; $labels[(string)$o['id']] = $o['label']; }

		$selected = $ids;
		$filter = false;
		$raw = null;
		$present = false;
		if (isset($_REQUEST['agents']) && (is_array($_REQUEST['agents']) || is_string($_REQUEST['agents']))) {
			$present = true; $raw = $_REQUEST['agents'];
		} elseif (!empty($_REQUEST['agents_form'])) {
			$present = true; $raw = [];
		} elseif (isset($_REQUEST['agent']) && is_string($_REQUEST['agent']) && trim($_REQUEST['agent']) !== '') {
			// Legacy single-agent links remain valid.
			$present = true; $raw = $_REQUEST['agent'];
		}

		if ($present) {
			$parts = null;
			if (is_array($raw)) {
				$parts = $raw;
			} elseif (is_string($raw)) {
				$s = trim($raw);
				if ($s === 'none') $parts = [];
				elseif ($s === '') $parts = null;   // explicit empty = all (canonical no-filter value)
				else $parts = explode(',', $s);
			}
			if ($parts !== null) {
				$allowed = array_flip($ids);
				$sel = [];
				foreach ($parts as $p) {
					if (!is_string($p) && !is_numeric($p)) continue;
					$p = preg_replace('/[^0-9A-Za-z_*#+-]/', '', trim((string)$p));
					if ($p !== '' && isset($allowed[$p]) && !in_array($p, $sel, true)) $sel[] = $p;
				}
				$selected = $sel;
				$filter = count($ids) > 0 && count($selected) !== count($ids);
			}
		}

		$param = '';
		if ($filter) $param = count($selected) === 0 ? 'none' : implode(',', $selected);
		return ['options' => $opts, 'ids' => $ids, 'selected' => $selected, 'labels' => $labels, 'filter' => $filter, 'param' => $param];
	}

	function pci_report_agent_summary($state) {
		$ids = $state['ids']; $sel = $state['selected']; $labels = $state['labels'];
		if (empty($state['options']) || empty($state['filter'])) return 'All agents';
		if (empty($sel)) return 'No agents';
		$excl = array_values(array_diff($ids, $sel));
		$lbl = function ($id) use ($labels) { return $labels[$id] ?? $id; };
		if (count($excl) === 1) return 'All identified except ' . $lbl($excl[0]);
		if (count($excl) === 2) return 'All identified except ' . $lbl($excl[0]) . ', ' . $lbl($excl[1]);
		if (count($sel) === 1) return $lbl($sel[0]);
		return count($sel) . ' of ' . count($ids) . ' agents';
	}

	function pci_report_agent_detail($state) {
		if (empty($state['filter'])) return 'All identified agents';
		if (empty($state['selected'])) return 'No agents selected';
		$labels = $state['labels'];
		return implode(', ', array_map(function ($id) use ($labels) { return $labels[$id] ?? $id; }, $state['selected']));
	}

	function pci_report_agent_dropdown($state) {
		$sel = $state['selected'];
		$opts = $state['options'];
		$sum = pci_report_agent_summary($state);
		$title = pci_report_agent_detail($state);
		$h = '<div class="ci-field ci-msel-field"><span>Agents</span><details class="ci-msel">'
			. '<summary class="ci-select ci-msel-sum" title="' . pci_h($title) . '">' . pci_h($sum) . '</summary>'
			. '<div class="ci-msel-menu"><input type="hidden" name="agents_form" value="1">';
		if (!$opts) {
			$h .= '<span class="ci-muted ci-small">No identified agents</span>';
		} else {
			foreach ($opts as $o) {
				$id = (string)$o['id'];
				$h .= '<label class="ci-check"><input type="checkbox" name="agents[]" value="' . pci_h($id) . '"'
					. (in_array($id, $sel, true) ? ' checked' : '') . '><span>' . pci_h($o['label']) . '</span></label>';
			}
		}
		$h .= '</div></details></div>';
		return $h;
	}

	// Adds "and <column> in (...)" for the selected agents, or "and 1 = 0" for none.
	function pci_report_agent_sql_filter($state, &$params, $column, $prefix = 'ag') {
		if (empty($state['filter'])) return '';
		if (empty($state['selected'])) return ' and 1 = 0';
		$ph = [];
		foreach ($state['selected'] as $i => $id) {
			$k = $prefix . $i;
			$ph[] = ':' . $k;
			$params[$k] = $id;
		}
		return ' and ' . $column . ' in (' . implode(', ', $ph) . ')';
	}
?>
