<?php
	// Short labels for report item headings and word-rule IDs.
	// A word rule's short_label is a single token (no spaces); the full name stays in title/legend.

	const PCI_ITEM_LABEL_MAX = 18;

	/** One-word ID for a word rule; falls back to a token from the name if the column is blank. */
	function pci_word_rule_short_id($rule) {
		$short = trim((string)($rule['short_label'] ?? ''));
		if ($short !== '') return $short;
		$name = trim((string)($rule['name'] ?? ''));
		$base = preg_match('/[A-Za-z0-9]+/', $name, $m) ? ucfirst(strtolower(substr($m[0], 0, 19))) : 'WordRule';
		$uid = substr(preg_replace('/[^a-f0-9]/i', '', (string)($rule['uuid'] ?? '')), 0, 4);
		return substr($base, 0, 24 - strlen($uid)) . $uid;
	}

	/** [rule uuid lower => ['name' => full name, 'short' => one-word ID]] for a domain. */
	function pci_word_rule_labels($database, $domain_uuid) {
		$out = [];
		$rows = $database->select("select uuid, name, short_label from v_pbx_ci_word_rules where domain_uuid = :d", ['d' => $domain_uuid], 'all');
		foreach (is_array($rows) ? $rows : [] as $r) {
			$out[strtolower((string)$r['uuid'])] = ['name' => (string)$r['name'], 'short' => pci_word_rule_short_id($r)];
		}
		return $out;
	}

	function pci_item_full_label($key, $labels) {
		$key = (string)$key;
		if (strpos($key, 'word:') === 0) return $labels[strtolower(substr($key, 5))]['name'] ?? 'Word rule (removed)';
		return $key;
	}

	function pci_item_short_label($key, $labels) {
		$key = (string)$key;
		if (strpos($key, 'word:') === 0) return $labels[strtolower(substr($key, 5))]['short'] ?? 'Removed';
		return $key;
	}

	/** Heat-map column label: short one-word ID only when the full label is too long; short items unchanged. */
	function pci_item_heat_label($key, $labels) {
		$full = pci_item_full_label($key, $labels);
		if (mb_strlen($full) <= PCI_ITEM_LABEL_MAX) return $full;
		if (strpos((string)$key, 'word:') !== 0) return mb_strimwidth($full, 0, PCI_ITEM_LABEL_MAX, '…');
		$short = pci_item_short_label($key, $labels);
		if ($short === '' || $short === $full) $short = 'Rule';
		return mb_strlen($short) <= PCI_ITEM_LABEL_MAX ? $short : mb_strimwidth($short, 0, PCI_ITEM_LABEL_MAX, '…');
	}

	/** True when $value is a usable one-word ID (letters/digits, optional - or _, max 24 chars). */
	function pci_valid_short_label($value) {
		return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,23}$/', (string)$value) === 1;
	}
?>
