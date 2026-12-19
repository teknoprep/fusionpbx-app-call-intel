<?php
// CLI render harness (test only): php render.php <page.php> [k=v&k=v] ; env PCI_USER_UUID, PCI_DOMAIN_UUID
// Simulates an authorised session for an EXISTING user (read-only; creates/changes no user, no password).
chdir('/var/www/fusionpbx');
$_SERVER['HTTP_USER_AGENT'] = 'pci-render-test'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'example.com';
$page = $argv[1]; parse_str($argv[2] ?? '', $_GET); $_REQUEST = $_GET;
if (!empty($argv[3])) $_SERVER['HTTP_RANGE'] = $argv[3];
$_SERVER['PHP_SELF'] = '/app/pbx_call_intel/' . $page; $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
$_SESSION = ['authorized' => true, 'user_uuid' => getenv('PCI_USER_UUID'), 'domain_uuid' => getenv('PCI_DOMAIN_UUID'),
	'username' => 'render-test', 'domain_name' => 'example.com', 'domains' => [], 'template_content' => '',
	'user_hash' => hash('sha256', 'pci-render-test'), 'session' => ['created' => time()],
	'user' => ['domain_uuid' => getenv('PCI_DOMAIN_UUID'), 'domain_name' => 'example.com', 'username' => 'render-test', 'user_uuid' => getenv('PCI_USER_UUID')]];
if (($ge = getenv('PCI_GROUPS')) !== false) { $i = 0; foreach (array_filter(array_map('trim', explode(',', $ge))) as $gn) { $_SESSION['groups'][$i++] = ['group_name' => $gn]; } }
register_shutdown_function(function () { fwrite(STDERR, 'HTTP ' . http_response_code() . "\n" . implode("\n", headers_list()) . "\n"); });
chdir('/var/www/fusionpbx/app/pbx_call_intel');
include '/var/www/fusionpbx/app/pbx_call_intel/' . $page;
