<?php
/**
 * Offline tests for scripts/ovh-autorenew.php against the mock OVH API.
 *
 * Usage: php tests/run-autorenew-tests.php <mock-base-url> <request-log-file> <state-file>
 * tests/run.sh starts a stateful mock and calls this.
 */

if ($argc < 4) {
    fwrite(STDERR, "usage: php tests/run-autorenew-tests.php <mock-base-url> <request-log-file> <state-file>\n");
    exit(2);
}
$mockBase = rtrim($argv[1], '/');
$requestLog = $argv[2];
$stateFile = $argv[3];
$script = dirname(__DIR__) . '/scripts/ovh-autorenew.php';

require __DIR__ . '/fixtures.php';
require $script;

$failures = 0;
$passes = 0;

function check($name, $ok, $detail = '')
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "PASS  $name\n";
    } else {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? ": $detail" : '') . "\n";
    }
}

function run_cli($args, $envOverrides = array(), $dropEnv = array())
{
    global $mockBase, $script;
    $env = array(
        'PATH' => (string) getenv('PATH'),
        'OVH_APPLICATION_KEY' => FIXTURE_APP_KEY,
        'OVH_APPLICATION_SECRET' => FIXTURE_APP_SECRET,
        'OVH_CONSUMER_KEY' => FIXTURE_CONSUMER,
        'OVH_ENDPOINT' => $mockBase,
    );
    foreach ($envOverrides as $key => $value) {
        $env[$key] = $value;
    }
    foreach ($dropEnv as $key) {
        unset($env[$key]);
    }
    $cmd = array_merge(array(PHP_BINARY, $script), $args);
    $descriptors = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $pipes = array();
    $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__), $env);
    if (!is_resource($proc)) {
        return array('code' => 255, 'stdout' => '', 'stderr' => 'proc_open failed', 'out' => 'proc_open failed');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return array(
        'code' => (int) $code,
        'stdout' => (string) $stdout,
        'stderr' => (string) $stderr,
        'out' => (string) $stdout . (string) $stderr,
    );
}

function requests()
{
    global $requestLog;
    $rows = array();
    if (is_file($requestLog)) {
        foreach (file($requestLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
    }
    return $rows;
}

function reset_mock($keepState = false)
{
    global $requestLog, $stateFile;
    file_put_contents($requestLog, '');
    if (!$keepState && is_file($stateFile)) {
        unlink($stateFile);
    }
}

function clear_log()
{
    global $requestLog;
    file_put_contents($requestLog, '');
}

function puts($rows)
{
    return array_values(array_filter($rows, function ($r) {
        return isset($r['method']) && $r['method'] === 'PUT';
    }));
}

function has_secret_leak($text)
{
    return strpos($text, FIXTURE_APP_KEY) !== false
        || strpos($text, FIXTURE_APP_SECRET) !== false
        || strpos($text, FIXTURE_CONSUMER) !== false
        || strpos($text, 'X-Ovh-Signature') !== false
        || strpos($text, '$1$') !== false;
}

function show($value)
{
    return json_encode($value, JSON_UNESCAPED_SLASHES);
}

function raw_request($route, $method, $body, $badSignature = false)
{
    global $mockBase;
    $time = trim((string) file_get_contents($mockBase . '/auth/time'));
    $url = $mockBase . $route;
    $secret = FIXTURE_APP_SECRET;
    if ($badSignature) {
        $secret = 'wrong-secret-value-xyz';
    }
    $signature = '$1$' . sha1($secret . '+' . FIXTURE_CONSUMER . '+' . $method . '+' . $url . '+' . $body . '+' . $time);
    $headers = "X-Ovh-Application: " . FIXTURE_APP_KEY . "\r\n"
        . "X-Ovh-Consumer: " . FIXTURE_CONSUMER . "\r\n"
        . "X-Ovh-Timestamp: " . $time . "\r\n"
        . "X-Ovh-Signature: " . $signature . "\r\n"
        . "Content-Type: application/json\r\n";
    $options = array('http' => array(
        'method' => $method,
        'header' => $headers,
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 10,
    ));
    $raw = file_get_contents($url, false, stream_context_create($options));
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                $status = (int) $m[1];
            }
        }
    }
    return array('status' => $status, 'body' => (string) $raw);
}

$validBody = '{"renew":{"automatic":false,"manualPayment":true,"forced":false,"period":12,"deleteAtExpiration":false}}';

// --- Usage, credentials and guards ---------------------------------------

$res = run_cli(array('--help'), array(), array('OVH_APPLICATION_KEY', 'OVH_APPLICATION_SECRET', 'OVH_CONSUMER_KEY', 'OVH_ENDPOINT'));
check('cli: --help exits 0 and lists status/apply and --apply/--dry-run',
    $res['code'] === 0 && strpos($res['out'], 'Usage:') !== false && strpos($res['out'], 'status') !== false
    && strpos($res['out'], '--apply') !== false && strpos($res['out'], '--dry-run') !== false, show($res));

foreach (array('OVH_APPLICATION_KEY', 'OVH_APPLICATION_SECRET', 'OVH_CONSUMER_KEY', 'OVH_ENDPOINT') as $envName) {
    reset_mock();
    $res = run_cli(array('status', 'auto-renew.example'), array(), array($envName));
    check('credentials: missing ' . $envName . ' fails naming that variable',
        $res['code'] !== 0 && strpos($res['out'], $envName) !== false && !has_secret_leak($res['out']), show($res));
}

$guardBody = array('renew' => array(
    'automatic' => false,
    'manualPayment' => true,
    'forced' => false,
    'period' => 12,
    'deleteAtExpiration' => false,
));
check('guard: valid serviceInfos renew body is accepted',
    ovh_autorenew_validate_write('/domain/auto-renew.example/serviceInfos', $guardBody) === '');
$deletionBody = $guardBody;
$deletionBody['renew']['deleteAtExpiration'] = true;
$deletionError = ovh_autorenew_validate_write('/domain/auto-renew.example/serviceInfos', $deletionBody);
check('guard: deleteAtExpiration:true is refused',
    $deletionError !== '' && strpos($deletionError, 'deleteAtExpiration') !== false, $deletionError);
check('guard: any other write route is refused',
    ovh_autorenew_validate_write('/domain/auto-renew.example/renew', $guardBody) !== '');
$extraBody = $guardBody;
$extraBody['domain'] = 'auto-renew.example';
check('guard: extra fields outside renew are refused',
    ovh_autorenew_validate_write('/domain/auto-renew.example/serviceInfos', $extraBody) !== '');

// --- status ---------------------------------------------------------------

reset_mock();
$res = run_cli(array('status', 'auto-renew.example'));
$rows = requests();
check('status: prints domain, expiry, renewalType and renew block',
    $res['code'] === 0 && strpos($res['out'], 'auto-renew.example') !== false
    && strpos($res['out'], 'expiration=2027-08-01') !== false
    && strpos($res['out'], 'renewalType=automaticV2012') !== false
    && strpos($res['out'], '"automatic":true') !== false, show($res));
check('status: makes GET requests only and no write', !puts($rows) && count($rows) >= 2, show($rows));
check('status: prints no secrets or signature header', !has_secret_leak($res['out']), $res['out']);

reset_mock();
$res = run_cli(array('status', 'deletion.example'));
check('status: flags deleteAtExpiration:true as will be deleted at expiry',
    $res['code'] === 0 && strpos($res['out'], 'will be deleted at expiry') !== false
    && strpos($res['out'], '"deleteAtExpiration":true') !== false, show($res));

reset_mock();
$res = run_cli(array('status', 'missing.example'));
check('status: 404 exits non-zero and explains account, region or spelling',
    $res['code'] !== 0 && strpos($res['out'], 'HTTP 404') !== false
    && strpos($res['out'], 'account') !== false && strpos($res['out'], 'region') !== false
    && strpos($res['out'], 'spelling') !== false, show($res));

// --- dry run default and explicit dry-run ---------------------------------

reset_mock();
$res = run_cli(array('apply', '--manual', 'auto-renew.example'));
$rows = requests();
check('dry-run: default prints current block and exact manual body, exits 0',
    $res['code'] === 0 && strpos($res['out'], 'dry-run auto-renew.example') !== false
    && strpos($res['out'], 'current={') !== false
    && strpos($res['out'], 'body=' . $validBody) !== false, show($res));
check('dry-run: sends no write request', !puts($rows) && count($rows) >= 2, show($rows));

reset_mock();
$res = run_cli(array('--auto', '--dry-run', 'manual.example'));
$autoBody = '{"renew":{"automatic":true,"manualPayment":false,"forced":false,"period":12,"deleteAtExpiration":false}}';
check('dry-run: --auto builds automatic:true manualPayment:false and writes nothing',
    $res['code'] === 0 && strpos($res['out'], 'body=' . $autoBody) !== false && !puts(requests()), show($res));

reset_mock();
$res = run_cli(array('apply', '--manual', '--apply', '--dry-run', 'auto-renew.example'));
check('dry-run: --apply and --dry-run together are refused',
    $res['code'] === 2 && strpos($res['out'], 'Choose only one of --apply and --dry-run') !== false
    && !requests(), show($res));

// --- apply, read-back and idempotency ------------------------------------

reset_mock();
$res = run_cli(array('apply', '--apply', '--manual', 'auto-renew.example'));
$rows = requests();
$updates = puts($rows);
check('apply manual: exits 0 and prints applied with read-back block',
    $res['code'] === 0 && strpos($res['out'], 'applied auto-renew.example') !== false
    && strpos($res['out'], '"automatic":false') !== false
    && strpos($res['out'], '"manualPayment":true') !== false
    && strpos($res['out'], '"deleteAtExpiration":false') !== false, show($res));
check('apply manual: sends exactly one PUT to the serviceInfos write route',
    count($updates) === 1 && $updates[0]['path'] === '/1.0/domain/auto-renew.example/serviceInfos', show($updates));
check('apply manual: recorded body is the exact guardrailed body',
    count($updates) === 1 && $updates[0]['body'] === $validBody, show($updates));
$putIndex = null;
$readbackIndex = null;
foreach ($rows as $i => $row) {
    if ($row['method'] === 'PUT') {
        $putIndex = $i;
    } elseif ($putIndex !== null && $row['method'] === 'GET' && $row['path'] === '/1.0/domain/auto-renew.example/serviceInfos') {
        $readbackIndex = $i;
    }
}
check('apply manual: reads serviceInfos back after the write',
    $putIndex !== null && $readbackIndex !== null && $readbackIndex > $putIndex, show($rows));
check('apply manual: output has no secret or signature', !has_secret_leak($res['out']), $res['out']);

clear_log();
$res = run_cli(array('apply', '--apply', '--manual', 'auto-renew.example'));
check('idempotent: an already-manual domain prints unchanged and exits 0',
    $res['code'] === 0 && strpos($res['out'], 'unchanged auto-renew.example') !== false
    && strpos($res['out'], '"automatic":false') !== false, show($res));
check('idempotent: unchanged sends no write', !puts(requests()), show(requests()));

clear_log();
$res = run_cli(array('--apply', '--auto', 'auto-renew.example'));
$updates = puts(requests());
check('apply auto: switches back with automatic:true manualPayment:false',
    $res['code'] === 0 && count($updates) === 1 && $updates[0]['body'] === $autoBody
    && strpos($res['out'], 'applied auto-renew.example') !== false
    && strpos($res['out'], '"automatic":true') !== false, show($res) . ' ' . show($updates));

// --- period selection -----------------------------------------------------

reset_mock();
$res = run_cli(array('apply', '--manual', '--dry-run', 'renew-period.example'));
check('period: keeps the current period when still in possibleRenewPeriod',
    $res['code'] === 0 && strpos($res['out'], 'body={"renew":{"automatic":false,"manualPayment":true,"forced":false,"period":24,"deleteAtExpiration":false}}') !== false,
    show($res));

reset_mock();
$res = run_cli(array('apply', '--manual', '--dry-run', 'bad-period.example'));
check('period: replaces an invalid period from possibleRenewPeriod',
    $res['code'] === 0 && strpos($res['out'], 'body=' . $validBody) !== false, show($res));

// --- multi-domain, JSON and failures -------------------------------------

reset_mock();
$res = run_cli(array('status', 'auto-renew.example', 'missing.example', 'manual.example'));
$posAuto = strpos($res['out'], 'status auto-renew.example');
$posMissing = strpos($res['out'], 'error missing.example');
$posManual = strpos($res['out'], 'status manual.example');
check('multi-domain: reports each domain and exits non-zero when one fails',
    $res['code'] !== 0 && $posAuto !== false && $posMissing !== false && $posManual !== false, show($res));
check('multi-domain: a failed domain does not stop the rest',
    $posAuto !== false && $posMissing !== false && $posManual !== false && $posAuto < $posMissing && $posMissing < $posManual,
    show($res));
check('multi-domain: status makes no writes', !puts(requests()), show(requests()));

reset_mock();
$res = run_cli(array('apply', '--manual', '--json', 'auto-renew.example'));
$decoded = json_decode($res['stdout'], true);
check('json: dry-run emits machine-readable result with proposed body',
    $res['code'] === 0 && is_array($decoded) && isset($decoded[0]) && $decoded[0]['domain'] === 'auto-renew.example'
    && $decoded[0]['action'] === 'dry-run' && $decoded[0]['body']['renew']['automatic'] === false
    && $decoded[0]['body']['renew']['manualPayment'] === true
    && $decoded[0]['body']['renew']['deleteAtExpiration'] === false, show($res));

reset_mock();
$res = run_cli(array('apply', '--apply', '--auto', 'noneditable.example', 'manual.example'));
$updates = puts(requests());
check('failures: a non-editable renew block fails with the OVH message and exits non-zero',
    $res['code'] !== 0 && strpos($res['out'], 'error noneditable.example') !== false
    && strpos($res['out'], 'not editable') !== false, show($res));
check('failures: the next domain is still processed after a failed write',
    strpos($res['out'], 'applied manual.example') !== false
    && count($updates) === 2
    && $updates[0]['path'] === '/1.0/domain/noneditable.example/serviceInfos'
    && $updates[1]['path'] === '/1.0/domain/manual.example/serviceInfos'
    && $updates[1]['body'] === $autoBody, show($res) . ' ' . show($updates));

reset_mock();
$res = run_cli(array('apply', '--apply', '--manual', 'missing.example'));
check('404 apply: exits non-zero and sends no write',
    $res['code'] !== 0 && strpos($res['out'], 'HTTP 404') !== false && !puts(requests()), show($res));

reset_mock();
$res = run_cli(array('status', 'auto-renew.example'), array('OVH_APPLICATION_SECRET' => 'leaked-secret-sentinel-xyz'));
check('secrets: errors never print secret, consumer key or signature',
    $res['code'] !== 0 && strpos($res['out'], 'Invalid signature') !== false
    && strpos($res['out'], 'leaked-secret-sentinel-xyz') === false
    && strpos($res['out'], FIXTURE_CONSUMER) === false
    && strpos($res['out'], 'X-Ovh-Signature') === false
    && strpos($res['out'], '$1$') === false, show($res));

// --- mock hardening -------------------------------------------------------

reset_mock();
$r = raw_request('/domain/auto-renew.example/renew', 'PUT', $validBody);
check('mock: rejects a signed PUT on any path other than serviceInfos',
    $r['status'] !== 200 && strpos($r['body'], 'serviceInfos') !== false, show($r));
$r = raw_request('/domain/auto-renew.example/serviceInfos', 'PATCH', $validBody);
check('mock: rejects a verb other than GET and the serviceInfos PUT',
    $r['status'] === 405, show($r));
$r = raw_request('/domain/auto-renew.example/serviceInfos', 'PUT', $validBody, true);
check('mock: checks the $1$ signature on the write route',
    $r['status'] === 400 && strpos($r['body'], 'INVALID_SIGNATURE') !== false, show($r));
$r = raw_request('/domain/auto-renew.example/serviceInfos', 'PUT', '{"renew":{"automatic":false,"manualPayment":true,"forced":false,"period":12,"deleteAtExpiration":true}}');
check('mock: refuses deleteAtExpiration:true even with a valid signature',
    $r['status'] === 400 && strpos($r['body'], 'deleteAtExpiration') !== false, show($r));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
