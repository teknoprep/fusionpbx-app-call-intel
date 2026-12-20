<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_audio_play')) { http_response_code(403); echo "access denied"; exit; }

	$id = $_GET['id'] ?? '';
	if (!pci_is_uuid($id)) { http_response_code(400); exit; }
	$database = database::new();
	$row = $database->select("select local_path, source_path from v_pbx_ci_calls where uuid = :id and domain_uuid = :d", ['id' => $id, 'd' => $_SESSION['domain_uuid']], 'row');
	if (empty($row)) { http_response_code(404); exit; }

	// Prefer OUR copy; fall back to the original recording on shared NFS (nodes have different local copies).
	// Never serve anything outside these two roots.
	$real = false;
	$candidates = [
		[(string)($row['local_path'] ?? ''), PCI_DATA_ROOT],
		[(string)($row['source_path'] ?? ''), '/usr/local/freeswitch/recordings'],
	];
	foreach ($candidates as [$candidate, $root]) {
		if ($candidate === '' || ($root_real = realpath($root)) === false) continue;
		$cand_real = realpath($candidate);
		if ($cand_real === false) continue;
		if (strpos($cand_real, rtrim($root_real, '/') . '/') !== 0) continue;
		if (!is_file($cand_real) || !is_readable($cand_real)) continue;
		$real = $cand_real; break;
	}
	if ($real === false) { http_response_code(404); exit; }
	$ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
	$types = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'm4a' => 'audio/mp4'];
	$ctype = $types[$ext] ?? 'application/octet-stream';

	session_write_close();
	$size = filesize($real);
	$start = 0; $end = $size - 1; $status = 200;
	if (isset($_SERVER['HTTP_RANGE'])) {
		if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
			http_response_code(416); header("Content-Range: bytes */$size"); exit;
		}
		if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
		else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
		if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
		$status = 206;
	}
	$fp = @fopen($real, 'rb');
	if ($fp === false) { http_response_code(404); exit; }
	http_response_code($status);
	header('Content-Type: ' . $ctype);
	header('Accept-Ranges: bytes');
	header('Cache-Control: private, no-store');
	header('X-Content-Type-Options: nosniff');
	if ($status === 206) header("Content-Range: bytes $start-$end/$size");
	header('Content-Length: ' . ($end - $start + 1));
	fseek($fp, $start);
	$left = $end - $start + 1;
	while ($left > 0 && !feof($fp)) { $chunk = fread($fp, min(65536, $left)); if ($chunk === false) break; echo $chunk; $left -= strlen($chunk); flush(); }
	fclose($fp);
