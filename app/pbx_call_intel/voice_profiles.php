<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_voice_profile_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_delete = permission_exists('pbx_call_intel_voice_profile_delete');
	$can_build = permission_exists('pbx_call_intel_voice_profile_build');

	function pci_b($v) { return $v === true || $v === 't' || $v === '1' || $v === 1; }
	function pci_name_norm($s) { return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$s)))); }
	function pci_person($database, $d, $u) {
		if (!pci_is_uuid($u)) return null;
		$r = $database->select("select uuid, name, name_norm, aliases, merged_into, confirmed from v_pbx_ci_people where uuid = :u and domain_uuid = :d", ['u' => $u, 'd' => $d], 'row');
		return empty($r) ? null : $r;
	}
	function pci_root($database, $d, $u) {
		$seen = [];
		while ($u && !isset($seen[$u])) {
			$seen[$u] = 1;
			$p = pci_person($database, $d, $u);
			if (!$p) return null;
			if (empty($p['merged_into'])) return $p['uuid'];
			$u = $p['merged_into'];
		}
		return null;
	}
	function pci_person_aliases($p) {
		$raw = $p['aliases'] ?? '[]';
		$v = is_string($raw) ? json_decode($raw, true) : $raw;
		if (!is_array($v)) $v = [];
		$out = [];
		foreach ($v as $a) { $a = trim((string)$a); if ($a !== '') $out[] = $a; }
		return array_values(array_unique($out));
	}
	function pci_do_merge($database, $d, $from, $to, $state, $sim = null, $evidence = []) {
		$f = pci_root($database, $d, $from); $t = pci_root($database, $d, $to);
		if (!$f || !$t || $f === $t) return false;
		$database->execute("update v_pbx_ci_people set merged_into = :t, update_date = now() where uuid = :f and domain_uuid = :d", ['t' => $t, 'f' => $f, 'd' => $d]);
		$database->execute("insert into v_pbx_ci_person_merges (uuid, domain_uuid, from_person, to_person, similarity, evidence, state, decided_at, decided_by)
			values (:u, :d, :f, :t, :s, cast(:e as jsonb), :st, now(), :a)
			on conflict (domain_uuid, from_person, to_person) do update set state = excluded.state, decided_at = now(), decided_by = excluded.decided_by",
			['u' => pci_uuid(), 'd' => $d, 'f' => $f, 't' => $t, 's' => $sim, 'e' => json_encode((object)$evidence), 'st' => $state, 'a' => $_SESSION['username'] ?? 'unknown']);
		pci_audit($database, $d, 'person_merge', $f, ['into' => $t, 'state' => $state]);
		return true;
	}

	if (!empty($_POST['action'])) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: voice_profiles.php'); exit; }
		$act = (string)$_POST['action'];
		$pu = is_string($_POST['person_uuid'] ?? '') ? (string)$_POST['person_uuid'] : '';
		$p = pci_person($database, $domain_uuid, $pu);
		if ($act === 'profile_person' && $can_build && $p) {
			$database->execute("update v_pbx_ci_people set profile_requested_at = now(), update_date = now() where uuid = :u and domain_uuid = :d", ['u' => $pu, 'd' => $domain_uuid]);
			pci_audit($database, $domain_uuid, 'person_profile_request', $pu, ['name' => $p['name']]);
			message::add('Profile build requested; the worker picks it up within a minute');
		} elseif ($act === 'toggle_confirm' && $can_build && $p) {
			$new = !pci_b($p['confirmed']);
			$database->execute("update v_pbx_ci_people set confirmed = :c, update_date = now() where uuid = :u and domain_uuid = :d", ['c' => $new ? 'true' : 'false', 'u' => $pu, 'd' => $domain_uuid]);
			pci_audit($database, $domain_uuid, 'person_confirm', $pu, ['confirmed' => $new]);
			message::add($new ? 'Confirmed' : 'Unconfirmed');
		} elseif ($act === 'rename' && $can_build && $p) {
			$name = trim(preg_replace('/\s+/', ' ', (string)($_POST['name'] ?? '')));
			$generic = ['agent', 'reception', 'office', 'front desk', 'main', 'sales', 'support', 'ring group', 'queue', 'manager', 'test'];
			$nn = pci_name_norm($name);
			if ($name === '' || mb_strlen($name) > 60 || preg_match('/\d/', $name) || preg_match('/^[\d\s-]*$/', $name) || $nn === '' || in_array(mb_strtolower($name), $generic, true) || in_array($nn, $generic, true)) {
				message::add('Invalid or generic name', 'negative');
			} else {
				$dupe = $database->select("select count(*) from v_pbx_ci_people where domain_uuid = :d and name_norm = :nn and uuid <> :u and merged_into is null", ['d' => $domain_uuid, 'nn' => $nn, 'u' => $pu], 'column');
				if ((int)$dupe > 0) { message::add('Another person already has that name; merge them instead', 'negative'); }
				else {
					$database->execute("update v_pbx_ci_people set name = :n, name_norm = :nn, update_date = now() where uuid = :u and domain_uuid = :d", ['n' => $name, 'nn' => $nn, 'u' => $pu, 'd' => $domain_uuid]);
					pci_audit($database, $domain_uuid, 'person_rename', $pu, ['from' => $p['name'], 'to' => $name]);
					message::add('Renamed');
				}
			}
		} elseif ($act === 'edit_person' && $can_build && $p) {
			$name = trim(preg_replace('/\s+/', ' ', (string)($_POST['name'] ?? '')));
			$generic = ['agent', 'reception', 'office', 'front desk', 'main', 'sales', 'support', 'ring group', 'queue', 'manager', 'test'];
			$nn = pci_name_norm($name);
			$aliases = []; $seen = [];
			foreach (preg_split('/[\r\n,]+/', (string)($_POST['aliases'] ?? '')) as $al) {
				$al = trim(preg_replace('/\s+/', ' ', $al));
				if ($al === '') continue;
				$key = strtolower($al);
				if (mb_strlen($al) > 60 || preg_match('/\d/', $al) || isset($seen[$key])) continue;
				$seen[$key] = 1; $aliases[] = $al;
			}
			$ext = trim((string)($_POST['extension'] ?? ''));
			$ext_rows = $database->select("select extension from v_extensions where domain_uuid = :d1 union select extension from v_pbx_ci_extension_people where domain_uuid = :d2", ['d1' => $domain_uuid, 'd2' => $domain_uuid], 'all');
			$ext_allowed = [];
			foreach (is_array($ext_rows) ? $ext_rows : [] as $er) $ext_allowed[] = (string)$er['extension'];
			if ($name === '' || mb_strlen($name) > 60 || preg_match('/\d/', $name) || preg_match('/^[\d\s-]*$/', $name) || $nn === '' || in_array(mb_strtolower($name), $generic, true) || in_array($nn, $generic, true)) {
				message::add('Invalid or generic name', 'negative');
			} elseif (count($aliases) > 30) {
				message::add('At most 30 aliases', 'negative');
			} elseif ($ext !== '' && !in_array($ext, $ext_allowed, true)) {
				message::add('Unknown extension for this domain', 'negative');
			} else {
				$dupe = $database->select("select count(*) from v_pbx_ci_people where domain_uuid = :d and name_norm = :nn and uuid <> :u and merged_into is null", ['d' => $domain_uuid, 'nn' => $nn, 'u' => $pu], 'column');
				if ((int)$dupe > 0) { message::add('Another person already has that name; merge them instead', 'negative'); }
				else {
					$confirmed = !empty($_POST['confirmed']);
					$old_name = (string)$p['name'];
					$old_aliases = pci_person_aliases($p);
					$database->execute("update v_pbx_ci_people set name = :n, name_norm = :nn, aliases = cast(:al as jsonb), confirmed = :c, update_date = now() where uuid = :u and domain_uuid = :d",
						['n' => $name, 'nn' => $nn, 'al' => json_encode(array_values($aliases), JSON_UNESCAPED_UNICODE), 'c' => $confirmed ? 'true' : 'false', 'u' => $pu, 'd' => $domain_uuid]);
					// manual extension assignment (AI call analysis only; never touches v_extensions)
					$database->execute("delete from v_pbx_ci_extension_people where domain_uuid = :d and person_uuid = :u and source = 'manual'", ['d' => $domain_uuid, 'u' => $pu]);
					if ($ext !== '') {
						$ex = $database->select("select uuid from v_pbx_ci_extension_people where domain_uuid = :d and extension = :e and person_uuid = :u limit 1", ['d' => $domain_uuid, 'e' => $ext, 'u' => $pu], 'row');
						if (!empty($ex['uuid'])) {
							$database->execute("update v_pbx_ci_extension_people set source = 'manual', confirmed = true, confidence = 1, update_date = now() where uuid = :id", ['id' => $ex['uuid']]);
						} else {
							$database->execute("insert into v_pbx_ci_extension_people (uuid, domain_uuid, extension, person_uuid, source, confidence, calls, evidence, confirmed, first_seen, last_seen, insert_date, update_date)
								values (:id, :d, :e, :u, 'manual', 1, 0, '[]'::jsonb, true, now(), now(), now(), now())",
								['id' => pci_uuid(), 'd' => $domain_uuid, 'e' => $ext, 'u' => $pu]);
						}
					}
					// keep the AI call-analysis view in step: the person's name and linked extension on their existing transcripts
					$names = array_values(array_unique(array_filter(array_merge([$old_name, $name], $old_aliases, $aliases), function ($x) { return trim((string)$x) !== ''; })));
					foreach ($names as $nm) {
						if ($ext !== '') {
							$database->execute("update v_pbx_ci_transcripts set agent_person = :n, agent_person_extension = :e, update_date = now() where domain_uuid = :d and lower(trim(agent_person)) = lower(trim(:old))",
								['n' => $name, 'e' => $ext, 'd' => $domain_uuid, 'old' => $nm]);
						} else {
							$database->execute("update v_pbx_ci_transcripts set agent_person = :n, update_date = now() where domain_uuid = :d and lower(trim(agent_person)) = lower(trim(:old))",
								['n' => $name, 'd' => $domain_uuid, 'old' => $nm]);
						}
					}
					pci_audit($database, $domain_uuid, 'person_edit', $pu, ['from' => $old_name, 'to' => $name, 'aliases' => count($aliases), 'extension' => $ext, 'confirmed' => $confirmed]);
					message::add('Person saved');
				}
			}
		} elseif ($act === 'merge' && $can_build) {
			$ma = is_string($_POST['merge_a'] ?? '') ? (string)$_POST['merge_a'] : $pu;
			$mb = is_string($_POST['merge_b'] ?? '') ? (string)$_POST['merge_b'] : '';
			$primary = is_string($_POST['primary'] ?? '') ? (string)$_POST['primary'] : (string)($_POST['into_uuid'] ?? '');
			$a = pci_person($database, $domain_uuid, $ma); $b = pci_person($database, $domain_uuid, $mb);
			if ($mb !== '' && $a && $b && $primary !== '' && in_array($primary, [$ma, $mb], true)) {
				$to = $primary === $ma ? $ma : $mb; $from = $primary === $ma ? $mb : $ma;
				if (pci_do_merge($database, $domain_uuid, $from, $to, 'accepted')) message::add('Merged (can be undone with Unmerge)');
				else message::add('Merge not possible', 'negative');
			} elseif ($p && $primary !== '' && pci_do_merge($database, $domain_uuid, $pu, $primary, 'accepted')) {
				message::add('Merged (can be undone with Unmerge)');
			} else { message::add('Merge not possible', 'negative'); }
		} elseif ($act === 'accept_merge' && $can_build && pci_is_uuid($_POST['merge_uuid'] ?? '')) {
			$m = $database->select("select from_person, to_person, similarity, evidence from v_pbx_ci_person_merges where uuid = :u and domain_uuid = :d and state = 'suggested'", ['u' => $_POST['merge_uuid'], 'd' => $domain_uuid], 'row');
			if (!empty($m) && pci_do_merge($database, $domain_uuid, $m['from_person'], $m['to_person'], 'accepted', $m['similarity'], json_decode((string)$m['evidence'], true) ?: [])) message::add('Merged (can be undone with Unmerge)');
			else message::add('Merge not possible', 'negative');
		} elseif ($act === 'dismiss' && $can_build && pci_is_uuid($_POST['merge_uuid'] ?? '')) {
			$database->execute("update v_pbx_ci_person_merges set state = 'dismissed', decided_at = now(), decided_by = :a where uuid = :u and domain_uuid = :d and state = 'suggested'", ['a' => $_SESSION['username'] ?? 'unknown', 'u' => $_POST['merge_uuid'], 'd' => $domain_uuid]);
			pci_audit($database, $domain_uuid, 'person_merge_dismiss', $_POST['merge_uuid'], []);
			message::add('Dismissed; this pair will not be suggested again');
		} elseif ($act === 'unmerge' && $can_build && $p && !empty($p['merged_into'])) {
			$database->execute("update v_pbx_ci_people set merged_into = null, update_date = now() where uuid = :u and domain_uuid = :d", ['u' => $pu, 'd' => $domain_uuid]);
			$database->execute("update v_pbx_ci_person_merges set state = 'split', decided_at = now(), decided_by = :a where domain_uuid = :d and from_person = :u and state in ('accepted','auto')", ['a' => $_SESSION['username'] ?? 'unknown', 'u' => $pu, 'd' => $domain_uuid]);
			pci_audit($database, $domain_uuid, 'person_split', $pu, ['name' => $p['name']]);
			message::add('Unmerged');
		} elseif ($act === 'delete_person' && $can_delete && $p) {
			$kids = $database->select("select count(*) from v_pbx_ci_people where merged_into = :u and domain_uuid = :d", ['u' => $pu, 'd' => $domain_uuid], 'column');
			if ((int)$kids === 0) {
				$a = ['u' => $pu, 'd' => $domain_uuid];
				$database->execute("delete from v_pbx_ci_voice_variants where person_uuid = :u and domain_uuid = :d", $a);
				$database->execute("delete from v_pbx_ci_extension_people where person_uuid = :u and domain_uuid = :d", $a);
				$database->execute("update v_pbx_ci_voice_checks set person_uuid = null, variant_uuid = null where domain_uuid = :d and person_uuid = :u", $a);
				$database->execute("update v_pbx_ci_calls set person_uuid = null, person_source = null, person_confidence = null where person_uuid = :u and domain_uuid = :d", $a);
				$database->execute("delete from v_pbx_ci_person_merges where (from_person = :u1 or to_person = :u2) and domain_uuid = :d", ['u1' => $pu, 'u2' => $pu, 'd' => $domain_uuid]);
				$database->execute("delete from v_pbx_ci_people where uuid = :u and domain_uuid = :d", $a);
				pci_audit($database, $domain_uuid, 'person_delete', $pu, ['name' => $p['name']]);
				message::add('Deleted');
			} else message::add('Unmerge the merged-in people first', 'negative');
		}
		header('Location: voice_profiles.php'); exit;
	}

	$s = pci_settings($database, $domain_uuid);
	$on = pci_b($s['voice_profiles_enabled']);
	$d = ['d' => $domain_uuid];
	$people = $database->select("select uuid, name, aliases, confirmed, merged_into, profile_requested_at,
			(select count(*) from v_pbx_ci_calls c where c.person_uuid = p.uuid and c.domain_uuid = p.domain_uuid) calls
		from v_pbx_ci_people p where domain_uuid = :d order by name", $d, 'all');
	if (!is_array($people)) $people = [];
	$byu = []; foreach ($people as $r) $byu[$r['uuid']] = $r;
	$root = function ($u) use ($byu) { $seen = []; while (isset($byu[$u]) && !empty($byu[$u]['merged_into']) && !isset($seen[$u])) { $seen[$u] = 1; $u = $byu[$u]['merged_into']; } return $u; };
	$roots = []; $kids = [];
	foreach ($people as $r) { $rt = $root($r['uuid']); if ($rt === $r['uuid'] || empty($r['merged_into'])) $roots[] = $r; else $kids[$rt][] = $r; }
	$ext = []; foreach ((array)$database->select("select person_uuid, extension, source, calls, confirmed from v_pbx_ci_extension_people where domain_uuid = :d order by calls desc", $d, 'all') as $r) $ext[$r['person_uuid']][] = $r;
	$man = []; foreach ((array)$database->select("select person_uuid, extension from v_pbx_ci_extension_people where domain_uuid = :d and source = 'manual' order by update_date desc", $d, 'all') as $r) { if (!isset($man[$r['person_uuid']])) $man[$r['person_uuid']] = $r['extension']; }
	$var = []; foreach ((array)$database->select("select person_uuid, extension, samples, status, detail, update_date from v_pbx_ci_voice_variants where domain_uuid = :d order by extension", $d, 'all') as $r) $var[$r['person_uuid']][] = $r;
	$chk = []; foreach ((array)$database->select("select person_uuid, count(*) n, sum(case when matched then 1 else 0 end) m from v_pbx_ci_voice_checks where domain_uuid = :d and person_uuid is not null group by person_uuid", $d, 'all') as $r) {
		$rt = $root($r['person_uuid']);
		if (!isset($chk[$rt])) $chk[$rt] = ['n' => 0, 'm' => 0];
		$chk[$rt]['n'] += (int)$r['n']; $chk[$rt]['m'] += (int)$r['m'];
	}
	$ext_opts = [];
	$exr = $database->select("select e.extension, e.effective_caller_id_name nm from v_extensions e where e.domain_uuid = :d1
		union all select ep.extension, '' from v_pbx_ci_extension_people ep where ep.domain_uuid = :d2 order by 1", ['d1' => $domain_uuid, 'd2' => $domain_uuid], 'all');
	foreach ((array)$exr as $r) { $k = (string)$r['extension']; if ($k === '' || isset($ext_opts[$k])) continue; $nm = trim((string)($r['nm'] ?? '')); $ext_opts[$k] = $k . ($nm !== '' ? ' - ' . $nm : ''); }
	uksort($ext_opts, 'strnatcasecmp');
	$edit_data = [];
	foreach ($roots as $r) $edit_data[$r['uuid']] = ['name' => (string)$r['name'], 'aliases' => pci_person_aliases($r), 'ext' => (string)($man[$r['uuid']] ?? ''), 'confirmed' => pci_b($r['confirmed'])];
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$tok = '<input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">';
	$form = function ($action, $fields, $btn, $cls = '', $confirm = '') use ($tok) {
		$h = '<form method="post" style="display:inline-block;margin:0 4px 2px 0;"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . pci_h(addslashes($confirm)) . '\');"' : '') . '><input type="hidden" name="action" value="' . pci_h($action) . '">' . $tok;
		foreach ($fields as $k => $v) $h .= '<input type="hidden" name="' . pci_h($k) . '" value="' . pci_h($v) . '">';
		return $h . '<input type="submit" class="ci-btn ci-btn-sm ' . $cls . '" value="' . pci_h($btn) . '"></form>';
	};
	$stcls = function ($st) { return $st === 'ready' ? 'ci-tag-cat' : (in_array($st, ['error', 'insufficient'], true) ? 'ci-tag-alert' : ''); };

	$document['title'] = 'Call Intelligence - voice profiles';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('voice_profiles.php', 'Voice profiles', 'Voice profiles belong to <b>people</b>, not extensions. Built locally from stereo recordings; no audio leaves this server.'); ?>
<?php if (!$on) { ?>
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-b"><p class="ci-muted" style="margin:0">Voice profiles are <b>disabled</b>: finished calls are not checked. You can still build profiles. Enable the feature in <a href="settings.php">Settings</a>.</p></div></section></div>
<?php } ?>
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-b"><p class="ci-muted" style="margin:0">
	A <b>person</b> is identified from what the agent says in the call (AI or greeting), then from the extension. An <b>extension</b> is only an observation: one person can use several extensions and an extension can be used by several people.
	A <b>profile variant</b> is the person's voice, built from calls where the name was actually heard (per extension and combined <code>*</code>). Select one person to <b>Edit</b> them, or two people and <b>Merge</b>; merging moves nothing and can always be undone with Unmerge.</p></div></section></div>
<div class="ci-grid"><section class="ci-card ci-c12 ci-flat"><div class="ci-card-h"><h2>People</h2></div><div class="ci-card-b">
<div id="person-actions" style="display:none;gap:8px;align-items:center;margin:0 0 12px 0">
	<button type="button" id="btn-edit" class="ci-btn ci-btn-sm" style="display:none">Edit</button>
	<button type="button" id="btn-merge" class="ci-btn ci-btn-sm" style="display:none">Merge</button>
	<span id="person-sel-note" class="ci-muted ci-small"></span>
</div>
<div class="ci-tablewrap">
<table class="ci-table" id="people-table">
<thead><tr><th style="width:30px"><input type="checkbox" id="person-check-all" title="Select all"></th><th>Name</th><th>Extensions</th><th>Profiles</th><th>Match rate</th><th></th></tr></thead><tbody>
<?php
$render = function ($r, $is_kid) use (&$render, $ext, $var, $chk, $kids, $form, $stcls, $can_build, $can_delete) {
	$u = $r['uuid'];
	$conf = pci_b($r['confirmed']);
	$exh = [];
	foreach ($ext[$u] ?? [] as $e) $exh[] = pci_h($e['extension']) . ' &times;' . (int)$e['calls'] . ' ' . pci_tag((string)$e['source'], '', 'how this extension was linked to the person') . (pci_b($e['confirmed']) ? ' &#10003;' : '');
	$vh = [];
	foreach ($var[$u] ?? [] as $v) $vh[] = pci_h($v['extension']) . ' (' . (int)$v['samples'] . ') ' . pci_tag((string)$v['status'], $stcls((string)$v['status']), (string)($v['detail'] ?? '') . ' ' . substr((string)$v['update_date'], 0, 19));
	$c = $chk[$u] ?? null;
	$rate = ($c && $c['n'] > 0) ? round(100 * $c['m'] / $c['n']) . '% (' . $c['m'] . '/' . $c['n'] . ')' : '-';
	$aliases = pci_person_aliases($r);
	echo '<tr data-person="' . pci_h($u) . '"><td style="white-space:nowrap">' . ($is_kid ? '' : '<input type="checkbox" class="ci-person-check" value="' . pci_h($u) . '" aria-label="Select ' . pci_h($r['name']) . '">') . '</td><td style="' . ($is_kid ? 'padding-left:28px;' : '') . '">' . ($is_kid ? '&#8627; ' : '') . '<b>' . pci_h($r['name']) . '</b> '
		. ($conf ? pci_tag('confirmed', 'ci-tag-cat') : '') . ' <span class="ci-muted">' . (int)$r['calls'] . ' calls</span>'
		. (!empty($r['profile_requested_at']) ? ' ' . pci_tag('build requested') : '')
		. ($aliases ? '<div class="ci-muted ci-small">aka ' . pci_h(implode(', ', $aliases)) . '</div>' : '') . '</td>';
	echo '<td>' . ($exh ? implode('<br>', $exh) : '-') . '</td><td>' . ($vh ? implode('<br>', $vh) : '-') . '</td><td>' . pci_h($is_kid ? '' : $rate) . '</td><td style="white-space:nowrap">';
	if ($can_build) {
		if ($is_kid) echo $form('unmerge', ['person_uuid' => $u], 'Unmerge');
		else echo $form('profile_person', ['person_uuid' => $u], $var[$u] ?? false ? 'Rebuild profile' : 'Build profile') . $form('toggle_confirm', ['person_uuid' => $u], $conf ? 'Unconfirm' : 'Confirm');
	}
	if ($can_delete && !$is_kid && empty($kids[$u])) echo $form('delete_person', ['person_uuid' => $u], 'Delete', 'ci-btn-danger', 'Delete this person with its voice profiles and checks? Calls stay, only their attribution is cleared.');
	echo '</td></tr>';
	foreach ($kids[$u] ?? [] as $k) $render($k, true);
};
foreach ($roots as $r) $render($r, false);
if (!$roots) echo '<tr><td colspan="6" class="ci-empty">No people yet.</td></tr>';
?>
</tbody></table></div></div></section></div>

<dialog id="editDialog" class="ci-modal" aria-labelledby="edit-title">
<form method="post" class="ci-modal-b"><?php echo $tok; ?>
	<input type="hidden" name="action" value="edit_person"><input type="hidden" name="person_uuid" id="edit-uuid" value="">
	<div class="ci-modal-h"><h2 id="edit-title">Edit person</h2><button type="button" class="ci-modal-x" data-close="editDialog" aria-label="Close">&times;</button></div>
	<div class="ci-modal-body">
		<label class="ci-field"><span>Name</span><input class="ci-input" type="text" name="name" id="edit-name" maxlength="60" required></label>
		<label class="ci-field"><span>Aliases (one per line)</span><textarea class="ci-textarea" name="aliases" id="edit-aliases" rows="5" placeholder="e.g. Johnny Smith&#10;Jane Doe"></textarea>
			<span class="ci-hint">Other spellings, pronunciations or married / maiden names used for AI call analysis.</span></label>
		<label class="ci-field"><span>Extension (AI call analysis only)</span><select class="ci-select" name="extension" id="edit-ext">
			<option value="">No manual extension</option>
			<?php foreach ($ext_opts as $v => $lb) echo '<option value="' . pci_h($v) . '">' . pci_h($lb) . '</option>'; ?>
		</select><span class="ci-hint">Assigns this person to an extension in Call Intelligence only; FusionPBX extensions are not changed.</span></label>
		<label class="ci-check"><input type="checkbox" name="confirmed" id="edit-confirmed" value="1"> Confirmed person</label>
	</div>
	<div class="ci-modal-f"><button type="button" class="ci-btn" data-close="editDialog">Cancel</button><button type="submit" class="ci-btn ci-btn-primary">Save person</button></div>
</form>
</dialog>

<dialog id="mergeDialog" class="ci-modal ci-modal-sm" aria-labelledby="merge-title">
<form method="post" class="ci-modal-b"><?php echo $tok; ?>
	<input type="hidden" name="action" value="merge"><input type="hidden" name="merge_a" id="merge-a" value=""><input type="hidden" name="merge_b" id="merge-b" value="">
	<div class="ci-modal-h"><h2 id="merge-title">Merge people</h2><button type="button" class="ci-modal-x" data-close="mergeDialog" aria-label="Close">&times;</button></div>
	<div class="ci-modal-body">
		<p class="ci-muted" style="margin-top:0">Who is the primary person after the merge?</p>
		<div id="merge-choices"></div>
		<p class="ci-hint">The other person is merged into the primary. Nothing is moved; use Unmerge to undo.</p>
	</div>
	<div class="ci-modal-f"><button type="button" class="ci-btn" data-close="mergeDialog">Cancel</button><button type="submit" class="ci-btn ci-btn-primary">Merge</button></div>
</form>
</dialog>

<script>
(function () {
	var people = <?php echo json_encode($edit_data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
	var checks = function () { return Array.prototype.slice.call(document.querySelectorAll('.ci-person-check:checked')); };
	var bar = document.getElementById('person-actions'), editBtn = document.getElementById('btn-edit'), mergeBtn = document.getElementById('btn-merge'), note = document.getElementById('person-sel-note');
	function update() {
		var s = checks();
		bar.style.display = (s.length === 1 || s.length === 2) ? 'flex' : 'none';
		editBtn.style.display = s.length === 1 ? '' : 'none';
		mergeBtn.style.display = s.length === 2 ? '' : 'none';
		note.textContent = s.length ? s.length + ' selected' : '';
	}
	document.addEventListener('change', function (e) {
		if (e.target.id === 'person-check-all') { document.querySelectorAll('.ci-person-check').forEach(function (c) { c.checked = e.target.checked; }); }
		update();
	});
	document.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { document.getElementById(b.getAttribute('data-close')).close(); }); });
	editBtn.addEventListener('click', function () {
		var s = checks(); if (s.length !== 1) return;
		var u = s[0].value, d = people[u] || {};
		document.getElementById('edit-uuid').value = u;
		document.getElementById('edit-name').value = d.name || '';
		document.getElementById('edit-aliases').value = (d.aliases || []).join('\n');
		document.getElementById('edit-ext').value = d.ext || '';
		document.getElementById('edit-confirmed').checked = !!d.confirmed;
		document.getElementById('editDialog').showModal();
	});
	mergeBtn.addEventListener('click', function () {
		var s = checks(); if (s.length !== 2) return;
		var a = s[0].value, b = s[1].value;
		document.getElementById('merge-a').value = a; document.getElementById('merge-b').value = b;
		var box = document.getElementById('merge-choices'); box.innerHTML = '';
		[a, b].forEach(function (u) {
			var lab = document.createElement('label'); lab.className = 'ci-check';
			var r = document.createElement('input'); r.type = 'radio'; r.name = 'primary'; r.value = u; r.required = true;
			var sp = document.createElement('span'); sp.textContent = (people[u] || {}).name || u;
			lab.appendChild(r); lab.appendChild(sp); box.appendChild(lab);
		});
		document.getElementById('mergeDialog').showModal();
	});
})();
</script>
<?php echo pci_page_close(); ?>
<?php require_once "resources/footer.php"; ?>
